<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mcp\Servers\ApiServer;
use App\Mcp\Tools\EchoTool;
use App\Mcp\Tools\GetServerInfoTool;
use App\Mcp\Tools\PingTool;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\SignsInMcpClients;
use Tests\TestCase;

/**
 * Covers the MCP endpoint at /api/mcp: routes/ai.php, App\Http\Middleware\EnsureMcpToken,
 * App\Mcp\Servers\ApiServer and its tools. Requests carry an access token from the MCP OAuth sign-in
 * (Tests\SignsInMcpClients); that flow, and every way the token stops working, is McpOAuthFeatureTest.
 *
 * The protocol is exercised through the full HTTP stack with real JSON-RPC, in both protocol eras:
 * the 2025 `initialize` handshake (what n8n and most clients speak today) and the 2026-07-28
 * stateless protocol (`server/discover`). Tool behaviour is also asserted through laravel/mcp's
 * own testing API. Interoperability with external clients (MCP Inspector, Claude Code) is verified
 * separately, against a running server — see docs/mcp.md.
 *
 * The rate limiter in front of the endpoint is not asserted: Tests\TestCase disables
 * ThrottleRequests for the whole suite.
 */
class McpFeatureTest extends TestCase
{
    use SignsInMcpClients;

    /**
     * The endpoint.
     */
    private string $endpoint = '/api/mcp';

    /**
     * An MCP access token for a signed-in user, obtained per test.
     */
    private string $n8nToken;

    /**
     * The one browser origin allowed in these tests.
     */
    private string $allowedOrigin = 'https://allowed.example.com';

    /**
     * Sign a client in for a fresh user and allow one browser origin.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['custom.mcp.allowed_origins' => $this->allowedOrigin]);
        $this->n8nToken = $this->signInMcpClient(User::factory()->create()->email)['access_token'];
    }

    /**
     * POST a JSON-RPC message to the endpoint.
     *
     * @param  array<string, mixed>  $message
     * @param  array<string, string>  $headers
     */
    private function rpc(array $message, array $headers = []): TestResponse
    {
        return $this->withHeaders([
            'Accept' => 'application/json, text/event-stream',
            ...$headers,
        ])->postJson($this->endpoint, $message);
    }

    /**
     * POST a JSON-RPC message as the n8n client, speaking the 2025 protocol.
     *
     * @param  array<string, mixed>  $params
     */
    private function legacyCall(string $method, array $params = [], int $id = 1): TestResponse
    {
        return $this->rpc(
            ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params],
            ['Authorization' => 'Bearer '.$this->n8nToken, 'MCP-Protocol-Version' => '2025-06-18']
        );
    }

    /**
     * The 2025 handshake request.
     *
     * @return array<string, mixed>
     */
    private function initializeMessage(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
            ],
        ];
    }

    #[Test]
    public function initializes_a2025_era_session_and_identifies_the_server(): void
    {
        $response = $this->rpc($this->initializeMessage(), ['Authorization' => 'Bearer '.$this->n8nToken]);

        $response->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', config('app.name'))
            ->assertJsonPath('result.serverInfo.version', ApiServer::VERSION);
        self::assertArrayHasKey('tools', $response->json('result.capabilities'));
    }

    #[Test]
    public function answers2026_era_discovery(): void
    {
        $response = $this->rpc([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'server/discover',
            'params' => [
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
                ],
            ],
        ], [
            'Authorization' => 'Bearer '.$this->n8nToken,
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'server/discover',
        ]);

        $response->assertOk();
        self::assertContains('2026-07-28', $response->json('result.supportedVersions'));
        self::assertArrayHasKey('tools', $response->json('result.capabilities'));
        self::assertSame(
            ['name' => config('app.name'), 'version' => ApiServer::VERSION],
            $response->json('result._meta')['io.modelcontextprotocol/serverInfo']
        );
    }

    #[Test]
    public function calls_a_tool_over_the2026_era_protocol(): void
    {
        $response = $this->rpc([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'echo',
                'arguments' => ['message' => 'Hello MCP'],
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
                ],
            ],
        ], [
            'Authorization' => 'Bearer '.$this->n8nToken,
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => 'echo',
        ]);

        $response->assertOk()
            ->assertJsonPath('result.resultType', 'complete')
            ->assertJsonPath('result.structuredContent', ['success' => true, 'message' => 'Hello MCP']);
    }

    #[Test]
    public function discovers_exactly_the_four_tools_in_a_stable_order_with_schemas(): void
    {
        $response = $this->legacyCall('tools/list')->assertOk();

        $tools = $response->json('result.tools');
        self::assertSame(['ping', 'echo', 'get_server_info', 'get_current_user'], array_column($tools, 'name'));

        foreach ($tools as $tool) {
            self::assertNotEmpty($tool['description']);
            self::assertSame('object', $tool['inputSchema']['type']);
            self::assertSame('object', $tool['outputSchema']['type']);
            self::assertTrue($tool['annotations']['readOnlyHint']);
            self::assertTrue($tool['annotations']['idempotentHint']);
        }

        $echo = $tools[1];
        self::assertSame(['message'], $echo['inputSchema']['required']);
        self::assertSame('string', $echo['inputSchema']['properties']['message']['type']);
        self::assertSame(EchoTool::MESSAGE_MAX_LENGTH, $echo['inputSchema']['properties']['message']['maxLength']);
    }

    #[Test]
    public function ping_answers_pong_over_http(): void
    {
        $this->legacyCall('tools/call', ['name' => 'ping', 'arguments' => (object) []])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent', ['success' => true, 'message' => 'pong']);
    }

    #[Test]
    public function echo_returns_its_message_unchanged_over_http(): void
    {
        $message = '  Hello MCP — ünïcødé ✓  ';

        $this->legacyCall('tools/call', ['name' => 'echo', 'arguments' => ['message' => $message]])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent', ['success' => true, 'message' => $message]);
    }

    #[Test]
    public function get_server_info_identifies_the_application_and_nothing_else(): void
    {
        $this->legacyCall('tools/call', ['name' => 'get_server_info', 'arguments' => (object) []])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent', [
                'name' => config('app.name'),
                'mcp' => true,
                'status' => 'ready',
                'version' => ApiServer::VERSION,
            ]);
    }

    #[Test]
    public function tools_behave_through_the_mcp_testing_api(): void
    {
        ApiServer::tool(PingTool::class)
            ->assertOk()
            ->assertStructuredContent(['success' => true, 'message' => 'pong']);

        ApiServer::tool(EchoTool::class, ['message' => 'Hello MCP'])
            ->assertOk()
            ->assertStructuredContent(['success' => true, 'message' => 'Hello MCP']);

        ApiServer::tool(GetServerInfoTool::class)
            ->assertOk()
            ->assertStructuredContent([
                'name' => config('app.name'),
                'mcp' => true,
                'status' => 'ready',
                'version' => ApiServer::VERSION,
            ]);
    }

    /**
     * Arguments `echo` must refuse.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidEchoArguments(): array
    {
        return [
            'an empty message' => [['message' => '']],
            'a whitespace-only message' => [['message' => '   ']],
            'a message over the maximum' => [['message' => str_repeat('x', EchoTool::MESSAGE_MAX_LENGTH + 1)]],
            'a non-string message' => [['message' => 42]],
            'no message' => [[]],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[Test]
    #[DataProvider('invalidEchoArguments')]
    public function echo_rejects_invalid_arguments_as_a_tool_error(array $arguments): void
    {
        $response = $this->legacyCall('tools/call', ['name' => 'echo', 'arguments' => (object) $arguments])->assertOk();

        $response->assertJsonPath('result.isError', true);
        self::assertNull($response->json('result.structuredContent'));
        self::assertNotEmpty($response->json('result.content.0.text'));
    }

    #[Test]
    public function echo_ignores_an_argument_its_open_schema_allows(): void
    {
        // The advertised inputSchema does not close the object (laravel/mcp offers no hook for
        // `additionalProperties: false`), so a schema-valid extra argument must not fail the call.
        $this->legacyCall('tools/call', ['name' => 'echo', 'arguments' => ['message' => 'hi', 'extra' => true]])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent', ['success' => true, 'message' => 'hi']);
    }

    #[Test]
    public function echo_accepts_a_message_of_exactly_the_maximum_length(): void
    {
        $message = str_repeat('x', EchoTool::MESSAGE_MAX_LENGTH);

        ApiServer::tool(EchoTool::class, ['message' => $message])
            ->assertOk()
            ->assertStructuredContent(['success' => true, 'message' => $message]);
    }

    #[Test]
    public function answers_an_unknown_tool_with_a_protocol_error(): void
    {
        // HTTP 200: a 2025-era client (the TS SDK v1 that n8n uses) treats any non-2xx as a transport
        // failure and never reads the JSON-RPC error inside it.
        $this->legacyCall('tools/call', ['name' => 'drop_database', 'arguments' => (object) []])
            ->assertOk()
            ->assertJsonPath('error.code', -32602);
    }

    #[Test]
    public function answers_an_unknown_method_with_method_not_found(): void
    {
        $this->legacyCall('tools/destroy', [], 7)
            ->assertOk()
            ->assertJsonPath('id', 7)
            ->assertJsonPath('error.code', -32601);
    }

    #[Test]
    public function keeps_the2026_era_status_for_an_unknown_method(): void
    {
        $this->rpc([
            'jsonrpc' => '2.0',
            'id' => 8,
            'method' => 'tools/destroy',
            'params' => [
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
                ],
            ],
        ], [
            'Authorization' => 'Bearer '.$this->n8nToken,
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/destroy',
        ])->assertNotFound()->assertJsonPath('error.code', -32601);
    }

    #[Test]
    public function treats_an_envelope_with_only_client_capabilities_as2026_era(): void
    {
        // laravel/mcp's own era rule (JsonRpcRequest::isLegacy): either envelope key makes it 2026-era,
        // so its 400 for the missing protocolVersion must not be rewritten to 200.
        $this->rpc([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/list',
            'params' => ['_meta' => ['io.modelcontextprotocol/clientCapabilities' => (object) []]],
        ], [
            'Authorization' => 'Bearer '.$this->n8nToken,
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ])->assertStatus(400)->assertJsonPath('error.code', -32602);
    }

    #[Test]
    public function keeps_the400_for_an_unsupported_legacy_protocol_version_header(): void
    {
        $this->rpc(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []],
            ['Authorization' => 'Bearer '.$this->n8nToken, 'MCP-Protocol-Version' => '2024-11-05']
        )->assertStatus(400);
    }

    #[Test]
    public function answers_malformed_json_with_a_json_rpc_parse_error(): void
    {
        $response = $this->call('POST', $this->endpoint, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->n8nToken,
        ], '{"jsonrpc": "2.0", ');

        $response->assertStatus(400);
        $response->assertJsonPath('error.code', -32700);
        self::assertStringNotContainsString('.php', $response->getContent());
    }

    #[Test]
    public function accepts_each_signed_in_client_with_its_own_token(): void
    {
        $secondToken = $this->signInMcpClient(User::factory()->create()->email)['access_token'];

        $this->rpc($this->initializeMessage(), ['Authorization' => 'Bearer '.$secondToken])
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', config('app.name'));
    }

    #[Test]
    public function refuses_a_request_without_a_token(): void
    {
        $response = $this->rpc($this->initializeMessage())->assertUnauthorized();

        // Where to sign in (RFC 9728 §5.1): what starts a client's OAuth flow.
        self::assertSame(
            'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/api/mcp').'"',
            $response->headers->get('WWW-Authenticate')
        );
    }

    /**
     * Authorization headers that must not authenticate.
     *
     * @return array<string, array{0: string}>
     */
    public static function invalidAuthorizationHeaders(): array
    {
        return [
            'an unknown token' => ['Bearer '.bin2hex(random_bytes(32))],
            'a non-Bearer scheme' => ['Basic '.base64_encode('n8n:secret')],
            'an empty bearer' => ['Bearer '],
        ];
    }

    #[Test]
    #[DataProvider('invalidAuthorizationHeaders')]
    public function refuses_an_invalid_credential(string $authorization): void
    {
        $this->rpc($this->initializeMessage(), ['Authorization' => $authorization])->assertUnauthorized();
    }

    #[Test]
    public function refuses_a_truncated_token(): void
    {
        $response = $this->rpc($this->initializeMessage(), ['Authorization' => 'Bearer '.substr($this->n8nToken, 0, -1)]);

        $response->assertUnauthorized();
        self::assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'));
    }

    #[Test]
    public function refuses_a_passport_user_token(): void
    {
        $userToken = $this->loginSystemAdminUser();
        $this->forgetAuthenticatedUsers();

        $this->rpc($this->initializeMessage(), ['Authorization' => 'Bearer '.$userToken])->assertUnauthorized();
    }

    #[Test]
    public function refuses_a_tool_call_without_a_token_before_executing_it(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'ping', 'arguments' => (object) []]]);

        $response->assertUnauthorized();
        self::assertStringNotContainsString('pong', $response->getContent());
    }

    #[Test]
    public function refuses_every_method_without_a_token(): void
    {
        $this->get($this->endpoint)->assertUnauthorized();
        $this->delete($this->endpoint)->assertUnauthorized();
    }

    #[Test]
    public function refuses_a_browser_origin_that_is_not_allowed_even_with_a_valid_token(): void
    {
        $this->rpc($this->initializeMessage(), [
            'Authorization' => 'Bearer '.$this->n8nToken,
            'Origin' => 'https://evil.example.com',
        ])->assertForbidden();
    }

    #[Test]
    public function refuses_a_localhost_origin_that_is_not_allowed(): void
    {
        // laravel/mcp's own origin check always lets localhost through; this application's does not.
        $this->rpc($this->initializeMessage(), [
            'Authorization' => 'Bearer '.$this->n8nToken,
            'Origin' => 'http://localhost:6274',
        ])->assertForbidden();
    }

    #[Test]
    public function serves_an_allowed_browser_origin(): void
    {
        $this->rpc($this->initializeMessage(), [
            'Authorization' => 'Bearer '.$this->n8nToken,
            'Origin' => $this->allowedOrigin,
        ])->assertOk();
    }

    #[Test]
    public function leaves_the_rest_api_unaffected(): void
    {
        $this->get('/up')->assertOk();
        $this->withHeaders(['Authorization' => 'Bearer '.$this->n8nToken])
            ->getJson('/api/users/auth')
            ->assertUnauthorized();
    }
}
