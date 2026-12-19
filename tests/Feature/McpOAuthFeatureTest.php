<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Repositories\SingleUseAuthCodeRepository;
use App\Repositories\SingleUseRefreshTokenRepository;
use App\Utils\McpSignInUtil;
use App\Utils\McpTokenUtil;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\SignsInMcpClients;
use Tests\TestCase;

/**
 * The MCP OAuth sign-in (routes/oauth.php, routes/ai.php): a client given only /api/mcp discovers where
 * to sign in, registers itself, sends the user through the API's own sign-in and consent pages, and calls
 * tools as that user until the user's sessions end. Refusals and the n8n request shapes are raw HTTP,
 * because a client library will not send them. Live interoperability (the MCP client SDK, Claude Code,
 * n8n) is verified separately against a running server; see docs/mcp.md.
 *
 * Not asserted: the `oauth`, `sign-in` and `mcp` rate limits. Tests\TestCase disables ThrottleRequests for
 * the whole suite; the budgets are `custom.rate_limits.*`. CSRF is not observable either: Laravel skips
 * the check while running tests, so the tests assert the route sits behind it and the forms carry the
 * token.
 */
class McpOAuthFeatureTest extends TestCase
{
    use SignsInMcpClients;

    /**
     * What n8n's "MCP OAuth2 API" credential registers (n8n source, packages/cli/src/oauth/oauth.service.ts):
     * its own callback, its own name, no grant_types and no token_endpoint_auth_method.
     */
    private string $n8nCallback = 'https://n8n.example.com/rest/oauth2-credential/callback';

    /**
     * A known issuer, so the metadata assertions are independent of the environment's APP_URL.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['mcp.authorization_server' => 'https://api.example.com']);
    }

    /**
     * POST tools/list to the MCP endpoint with a bearer token.
     */
    private function callMcp(string $accessToken): TestResponse
    {
        $this->forgetAuthenticatedUsers();

        return $this->withHeaders([
            'Authorization' => 'Bearer '.$accessToken,
            'Accept' => 'application/json, text/event-stream',
        ])->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []]);
    }

    /**
     * Call get_current_user with a bearer token.
     */
    private function getCurrentUser(string $accessToken): TestResponse
    {
        $this->forgetAuthenticatedUsers();

        return $this->withHeaders([
            'Authorization' => 'Bearer '.$accessToken,
            'Accept' => 'application/json, text/event-stream',
        ])->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'get_current_user', 'arguments' => (object) []],
        ])->assertOk();
    }

    /**
     * A REST request with a bearer token.
     *
     * @param  array<string, mixed>  $data
     */
    private function rest(string $method, string $uri, string $accessToken, array $data = []): TestResponse
    {
        $this->forgetAuthenticatedUsers();

        return $this->withHeaders(['Authorization' => 'Bearer '.$accessToken])->json($method, $uri, $data);
    }

    #[Test]
    public function refuses_an_unauthenticated_call_with_a_challenge_naming_the_resource_metadata(): void
    {
        $response = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();

        self::assertStringContainsString(
            'resource_metadata="'.url('/.well-known/oauth-protected-resource/api/mcp').'"',
            (string) $response->headers->get('WWW-Authenticate')
        );
    }

    #[Test]
    public function serves_protected_resource_metadata_naming_this_endpoint_and_its_authorization_server(): void
    {
        foreach (['/.well-known/oauth-protected-resource/api/mcp', '/.well-known/oauth-protected-resource'] as $path) {
            $this->getJson($path)
                ->assertOk()
                ->assertExactJson([
                    'resource' => 'https://api.example.com/api/mcp',
                    'authorization_servers' => ['https://api.example.com'],
                    'scopes_supported' => ['mcp:use'],
                    'bearer_methods_supported' => ['header'],
                ]);
        }

        // No other resource exists.
        $this->getJson('/.well-known/oauth-protected-resource/foo/bar')->assertNotFound();
    }

    #[Test]
    public function pins_every_advertised_url_to_the_issuer_whatever_the_host_header_says(): void
    {
        foreach (['/.well-known/oauth-authorization-server', '/.well-known/oauth-protected-resource/api/mcp'] as $path) {
            $body = $this->withHeaders(['Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example'])->getJson($path)->assertOk()->json();
            $urls = array_filter(array_merge(...array_map(fn (mixed $value): array => (array) $value, array_values($body))), fn (mixed $value): bool => is_string($value) && str_starts_with($value, 'http'));

            self::assertNotEmpty($urls);
            foreach ($urls as $url) {
                self::assertStringStartsWith('https://api.example.com', $url, $path);
            }
        }
    }

    #[Test]
    public function serves_authorization_server_metadata_with_pkce_s256_and_registration(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('issuer', 'https://api.example.com')
            ->assertJsonPath('authorization_endpoint', 'https://api.example.com/oauth/authorize')
            ->assertJsonPath('token_endpoint', 'https://api.example.com/oauth/token')
            ->assertJsonPath('registration_endpoint', 'https://api.example.com/oauth/register')
            ->assertJsonPath('token_endpoint_auth_methods_supported', ['none'])
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('response_types_supported', ['code']);
    }

    #[Test]
    public function connects_a_client_and_tools_act_as_the_signed_in_user(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findByName('system_admin', 'api'));

        $tokens = $this->signInMcpClient($user->email);

        $this->getCurrentUser($tokens['access_token'])->assertJsonPath('result.structuredContent', [
            'id' => (string) $user->id,
            'email' => $user->email,
            'roles' => ['system_admin'],
        ]);
    }

    #[Test]
    public function identifies_a_user_with_no_role_as_having_none(): void
    {
        $user = User::factory()->create();
        $tokens = $this->signInMcpClient($user->email);

        $this->getCurrentUser($tokens['access_token'])->assertJsonPath('result.structuredContent.roles', []);
    }

    #[Test]
    public function accepts_the_username_as_the_sign_in_identifier(): void
    {
        $user = User::factory()->create();
        $tokens = $this->signInMcpClient($user->username);

        $this->getCurrentUser($tokens['access_token'])->assertJsonPath('result.structuredContent.id', (string) $user->id);
    }

    #[Test]
    public function renews_access_with_a_rotating_refresh_token(): void
    {
        $tokens = $this->signInMcpClient(User::factory()->create()->email);

        $renewed = $this->refreshTokens(['refresh_token' => $tokens['refresh_token'], 'client_id' => $tokens['client_id']])->assertOk();

        $this->callMcp((string) $renewed->json('access_token'))->assertOk();
        self::assertNotSame($tokens['refresh_token'], $renewed->json('refresh_token'));
        // The used refresh token is spent.
        $this->refreshTokens(['refresh_token' => $tokens['refresh_token'], 'client_id' => $tokens['client_id']])->assertStatus(400);
    }

    #[Test]
    public function connects_n8ns_credential_without_a_client_id_using_pkce_and_resource(): void
    {
        $user = User::factory()->create();
        $registered = $this->postJson('/oauth/register', [
            'client_name' => 'n8n',
            'redirect_uris' => [$this->n8nCallback],
            'response_types' => ['code'],
            'scope' => 'mcp:use',
        ])->assertCreated();

        $registered->assertJsonPath('token_endpoint_auth_method', 'none');
        self::assertNull($registered->json('client_secret'));
        $clientId = (string) $registered->json('client_id');
        $pkce = $this->pkcePair();
        $resource = url('/api/mcp');

        $this->newBrowser();
        $url = $this->authorizationUrl($clientId, $pkce['challenge'], ['resource' => $resource], $this->n8nCallback);
        $redirect = $this->decide($this->signInToConsent($url, $user->email), $clientId);
        $location = (string) $redirect->headers->get('Location');
        self::assertStringStartsWith($this->n8nCallback.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame('state-123', $query['state']);

        $tokens = $this->exchangeCode([
            'code' => $query['code'],
            'redirect_uri' => $this->n8nCallback,
            'client_id' => $clientId,
            'code_verifier' => $pkce['verifier'],
            'resource' => $resource,
        ])->assertOk()->assertJsonPath('token_type', 'Bearer');

        $this->callMcp((string) $tokens->json('access_token'))->assertOk();
        $this->refreshTokens([
            'refresh_token' => (string) $tokens->json('refresh_token'),
            'client_id' => $clientId,
            'resource' => $resource,
        ])->assertOk();
    }

    #[Test]
    public function declining_consent_sends_access_denied_and_no_code(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $url = $this->authorizationUrl($clientId, $this->pkcePair()['challenge']);

        $query = $this->callbackQuery($this->decide($this->signInToConsent($url, $user->email), $clientId, false));

        self::assertSame('access_denied', $query['error']);
        self::assertArrayNotHasKey('code', $query);
    }

    /**
     * Sign-in attempts that must be refused, and the message each gets.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedSignIns(): array
    {
        return [
            'a wrong password' => ['wrong-password', 'These credentials do not match our records.'],
            'an unknown account' => ['unknown', 'These credentials do not match our records.'],
            'an unverified account' => ['unverified', 'Your email address is not verified.'],
            'a deleted account' => ['deleted', 'These credentials do not match our records.'],
        ];
    }

    #[Test]
    #[DataProvider('refusedSignIns')]
    public function refuses_a_sign_in_leaving_the_client_unconnected(string $case, string $message): void
    {
        $user = match ($case) {
            'unverified' => User::factory()->unverified()->create(),
            default => User::factory()->create(),
        };
        $identifier = $case === 'unknown' ? 'nobody@example.com' : $user->email;
        $password = $case === 'wrong-password' ? 'not-the-password' : 'password';

        if ($case === 'deleted') {
            $user->delete();
        }

        $clientId = $this->registerMcpClient();
        $url = $this->authorizationUrl($clientId, $this->pkcePair()['challenge']);
        $this->browser('GET', $url)->assertRedirect(route('mcp.oauth.login'));

        $this->browser('POST', '/oauth/login', ['identifier' => $identifier, 'password' => $password])
            ->assertRedirect(route('mcp.oauth.login'));
        self::assertStringContainsString(e($message), (string) $this->browser('GET', '/oauth/login')->getContent());

        // Still not signed in: the authorization request is sent back to the sign-in page.
        $this->browser('GET', $url)->assertRedirect(route('mcp.oauth.login'));
        self::assertSame(0, DB::table('oauth_auth_codes')->count());
    }

    /**
     * Redirect URIs a client must not register.
     *
     * @return array<string, array{0: string}>
     */
    public static function forbiddenRedirects(): array
    {
        return [
            'plain http to a public host' => ['http://n8n.example.com/callback'],
            'a custom scheme' => ['cursor://callback'],
            'a fragment' => ['https://claude.ai/callback#x'],
        ];
    }

    #[Test]
    #[DataProvider('forbiddenRedirects')]
    public function refuses_to_register_a_forbidden_redirect(string $redirectUri): void
    {
        $this->postJson('/oauth/register', ['client_name' => 'Bad', 'redirect_uris' => [$redirectUri]])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    #[Test]
    public function narrows_https_redirects_to_the_configured_origins(): void
    {
        config(['custom.mcp.oauth.redirect_domains' => 'https://claude.ai']);

        $this->postJson('/oauth/register', ['client_name' => 'Other', 'redirect_uris' => [$this->n8nCallback]])->assertStatus(400);
        $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])->assertCreated();
        $this->postJson('/oauth/register', ['client_name' => 'Local', 'redirect_uris' => [$this->loopbackRedirect]])->assertCreated();
    }

    /**
     * Authorization request variants that must be refused, with the OAuth error each gets.
     *
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function refusedAuthorizationRequests(): array
    {
        return [
            'PKCE plain' => [['code_challenge_method' => 'plain'], 'invalid_request'],
            'no code challenge method' => [['code_challenge_method' => ''], 'invalid_request'],
            'another resource' => [['resource' => 'https://other.example.com/mcp'], 'invalid_target'],
        ];
    }

    /**
     * @param  array<string, string>  $extra
     */
    #[Test]
    #[DataProvider('refusedAuthorizationRequests')]
    public function refuses_an_authorization_request_without_redirecting(array $extra, string $error): void
    {
        $clientId = $this->registerMcpClient();

        $response = $this->browser('GET', $this->authorizationUrl($clientId, $this->pkcePair()['challenge'], $extra));

        $response->assertStatus(400)->assertJsonPath('error', $error);
        self::assertNull($response->headers->get('Location'));
    }

    #[Test]
    public function refuses_an_unregistered_redirect_without_redirecting_to_it(): void
    {
        $clientId = $this->registerMcpClient();

        $response = $this->browser('GET', $this->authorizationUrl($clientId, $this->pkcePair()['challenge'], [], 'https://evil.example/callback'));

        self::assertGreaterThanOrEqual(400, $response->getStatusCode());
        self::assertStringNotContainsString('evil.example', (string) $response->headers->get('Location'));
    }

    #[Test]
    public function accepts_a127_loopback_redirect_on_another_port_but_matches_localhost_exactly(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient(['redirect_uris' => ['http://127.0.0.1:9876/callback', $this->loopbackRedirect]]);

        // RFC 8252 §7.3: the port of an IP loopback redirect may change between sign-ins.
        $consent = $this->signInToConsent(
            $this->authorizationUrl($clientId, $this->pkcePair()['challenge'], [], 'http://127.0.0.1:4321/callback'),
            $user->email
        );
        self::assertStringStartsWith('http://127.0.0.1:4321/callback?', (string) $this->decide($consent, $clientId)->headers->get('Location'));

        // league/oauth2-server extends that only to IP literals, so a `localhost` redirect must match exactly.
        $this->newBrowser();
        $response = $this->browser('GET', $this->authorizationUrl($clientId, $this->pkcePair()['challenge'], [], 'http://localhost:4321/callback'));
        self::assertGreaterThanOrEqual(400, $response->getStatusCode());
    }

    #[Test]
    public function refuses_a_wrong_code_verifier_and_a_redeemed_code(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $pkce = $this->pkcePair();
        $consent = $this->signInToConsent($this->authorizationUrl($clientId, $pkce['challenge']), $user->email);
        $code = $this->callbackQuery($this->decide($consent, $clientId))['code'];
        $fields = ['code' => $code, 'redirect_uri' => $this->loopbackRedirect, 'client_id' => $clientId];

        // The first redemption attempt spends the code, even one whose verifier then fails.
        $this->exchangeCode([...$fields, 'code_verifier' => $this->pkcePair()['verifier']])->assertStatus(400);
        $this->exchangeCode([...$fields, 'code_verifier' => $pkce['verifier']])->assertStatus(400);
    }

    #[Test]
    public function a_redeemed_code_cannot_be_redeemed_again(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $pkce = $this->pkcePair();
        $consent = $this->signInToConsent($this->authorizationUrl($clientId, $pkce['challenge']), $user->email);
        $code = $this->callbackQuery($this->decide($consent, $clientId))['code'];
        $fields = ['code' => $code, 'redirect_uri' => $this->loopbackRedirect, 'client_id' => $clientId, 'code_verifier' => $pkce['verifier']];

        $this->exchangeCode($fields)->assertOk();
        $this->exchangeCode($fields)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    #[Test]
    public function an_mcp_token_is_refused_by_the_rest_api(): void
    {
        $tokens = $this->signInMcpClient(User::factory()->create()->email);

        $this->rest('GET', '/api/users/auth', $tokens['access_token'])->assertUnauthorized();
        $this->rest('POST', '/api/auth/sign-out-all', $tokens['access_token'])->assertUnauthorized();
    }

    #[Test]
    public function a_rest_sign_in_token_is_refused_by_mcp(): void
    {
        $user = User::factory()->create();
        $restToken = $this->login($user->email);

        $this->rest('GET', '/api/users/auth', $restToken)->assertOk();
        $this->callMcp($restToken)->assertUnauthorized();
    }

    /**
     * Assert the MCP client can no longer call the endpoint or renew its access.
     *
     * @param  array{access_token: string, refresh_token: string, client_id: string}  $tokens
     */
    private function assertAccessEnded(array $tokens): void
    {
        $response = $this->callMcp($tokens['access_token'])->assertUnauthorized();
        // The refused client is pointed back at sign-in.
        self::assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'));
        $this->refreshTokens(['refresh_token' => $tokens['refresh_token'], 'client_id' => $tokens['client_id']])->assertStatus(400);
    }

    #[Test]
    public function access_ends_after_sign_out_everywhere(): void
    {
        $user = User::factory()->create();
        $tokens = $this->signInMcpClient($user->email);

        $this->rest('POST', '/api/auth/sign-out-all', $this->login($user->email))->assertNoContent();

        $this->assertAccessEnded($tokens);
    }

    #[Test]
    public function access_ends_after_the_user_changes_their_password(): void
    {
        $user = User::factory()->create();
        $tokens = $this->signInMcpClient($user->email);

        $this->rest('PUT', '/api/users/auth/password', $this->login($user->email), [
            'currentPassword' => 'password',
            'password' => 'a-new-password-1',
            'passwordConfirmation' => 'a-new-password-1',
        ])->assertNoContent();

        $this->assertAccessEnded($tokens);
    }

    #[Test]
    public function access_ends_after_an_administrator_resets_the_password(): void
    {
        $user = User::factory()->create();
        $tokens = $this->signInMcpClient($user->email);

        $this->rest('PUT', "/api/users/{$user->id}/password", $this->loginSystemAdminUser(), [
            'password' => 'a-new-password-1',
            'passwordConfirmation' => 'a-new-password-1',
        ])->assertNoContent();

        $this->assertAccessEnded($tokens);
    }

    #[Test]
    public function access_ends_when_the_account_is_deleted(): void
    {
        $user = User::factory()->create();
        $tokens = $this->signInMcpClient($user->email);

        $this->rest('DELETE', "/api/users/{$user->id}", $this->loginSystemAdminUser())->assertNoContent();

        $this->assertAccessEnded($tokens);
    }

    #[Test]
    public function access_ends_when_the_access_token_expires(): void
    {
        // The guard checks the token's own `exp`, fixed at issue, so the token is issued to expire at once.
        Passport::tokensExpireIn(now()->addSecond());
        $tokens = $this->signInMcpClient(User::factory()->create()->email);
        sleep(2);

        $this->callMcp($tokens['access_token'])->assertUnauthorized();
    }

    #[Test]
    public function a_code_issued_before_sign_out_everywhere_cannot_be_redeemed_after_it(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $pkce = $this->pkcePair();
        $consent = $this->signInToConsent($this->authorizationUrl($clientId, $pkce['challenge']), $user->email);
        $code = $this->callbackQuery($this->decide($consent, $clientId))['code'];

        $this->rest('POST', '/api/auth/sign-out-all', $this->login($user->email))->assertNoContent();

        $this->exchangeCode([
            'code' => $code,
            'redirect_uri' => $this->loopbackRedirect,
            'client_id' => $clientId,
            'code_verifier' => $pkce['verifier'],
        ])->assertStatus(400);
    }

    #[Test]
    public function signing_in_again_restores_access_with_a_new_token(): void
    {
        $user = User::factory()->create();
        $this->signInMcpClient($user->email);
        $this->rest('POST', '/api/auth/sign-out-all', $this->login($user->email))->assertNoContent();
        // A sign-in in the same second as the revocation counts as before it.
        $this->travel(1)->seconds();

        $tokens = $this->signInMcpClient($user->email);

        $this->callMcp($tokens['access_token'])->assertOk();
    }

    #[Test]
    public function the_pages_cannot_be_framed_and_load_nothing_from_elsewhere(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient(['redirect_uris' => [$this->n8nCallback]]);
        $url = $this->authorizationUrl($clientId, $this->pkcePair()['challenge'], [], $this->n8nCallback);

        $this->browser('GET', $url);
        $login = $this->browser('GET', '/oauth/login')->assertOk();
        $consent = $this->signInToConsent($url, $user->email);

        foreach ([$login, $consent] as $page) {
            self::assertSame('DENY', $page->headers->get('X-Frame-Options'));
            $csp = (string) $page->headers->get('Content-Security-Policy');
            self::assertStringContainsString("frame-ancestors 'none'", $csp);
            self::assertStringContainsString("default-src 'none'", $csp);
            self::assertStringContainsString("script-src 'none'", $csp);
            self::assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        }

        // The consent post ends at the client: its origin is allowed, no other.
        self::assertStringContainsString("form-action 'self' https://n8n.example.com", (string) $consent->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function the_consent_page_shows_the_client_name_escaped_and_the_registered_redirect(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient(['client_name' => '<script>alert("x")</script>', 'redirect_uris' => [$this->n8nCallback]]);

        $consent = $this->signInToConsent(
            $this->authorizationUrl($clientId, $this->pkcePair()['challenge'], [], $this->n8nCallback),
            $user->email
        );

        $html = (string) $consent->getContent();
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringContainsString(e('<script>alert("x")</script>'), $html);
        self::assertStringContainsString($this->n8nCallback, $html);
        self::assertStringContainsString($user->email, $html);
    }

    #[Test]
    public function the_forms_sit_behind_csrf_protection_and_carry_the_token(): void
    {
        // The middleware groups are attached to the router when the HTTP kernel is built.
        $this->app->make(Kernel::class);

        foreach (['mcp.oauth.login.submit', 'passport.authorizations.approve', 'passport.authorizations.deny'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            self::assertNotNull($route, $name);
            self::assertContains(PreventRequestForgery::class, app('router')->gatherRouteMiddleware($route), $name);
        }

        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $url = $this->authorizationUrl($clientId, $this->pkcePair()['challenge']);
        $this->browser('GET', $url);
        self::assertStringContainsString('name="_token"', (string) $this->browser('GET', '/oauth/login')->getContent());
        self::assertSame(2, substr_count((string) $this->signInToConsent($url, $user->email)->getContent(), 'name="_token"'));
    }

    #[Test]
    public function asks_for_the_password_and_consent_again_on_the_next_authorization(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $url = $this->authorizationUrl($clientId, $this->pkcePair()['challenge']);
        $this->decide($this->signInToConsent($url, $user->email), $clientId);

        // Same browser, same client, a token already granted: still the sign-in page, then consent again.
        $this->browser('GET', $url)->assertRedirect(route('mcp.oauth.login'));
        $this->signInToConsent($url, $user->email)->assertSee('Allow access?');
    }

    #[Test]
    public function refuses_an_unauthenticated_get_or_delete_with_the_same_challenge(): void
    {
        foreach (['GET', 'DELETE'] as $method) {
            $response = $this->json($method, '/api/mcp')->assertUnauthorized();
            self::assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'), $method);
        }
    }

    #[Test]
    public function a_wildcard_scope_still_yields_an_mcp_token_that_rest_refuses(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $pkce = $this->pkcePair();
        $url = $this->authorizationUrl($clientId, $pkce['challenge'], ['scope' => '*']);
        $code = $this->callbackQuery($this->decide($this->signInToConsent($url, $user->email), $clientId))['code'];

        $tokens = $this->exchangeCode([
            'code' => $code,
            'redirect_uri' => $this->loopbackRedirect,
            'client_id' => $clientId,
            'code_verifier' => $pkce['verifier'],
        ])->assertOk();

        // Usable on MCP (which requires `mcp:use`), refused on REST.
        $this->rest('GET', '/api/users/auth', (string) $tokens->json('access_token'))->assertUnauthorized();
        $this->callMcp((string) $tokens->json('access_token'))->assertOk();
    }

    #[Test]
    public function a_token_from_the_mcp_sign_in_is_an_mcp_token_whatever_its_scopes(): void
    {
        $clientId = $this->registerMcpClient();
        $personalClientId = (string) DB::table('oauth_clients')->whereJsonContains('grant_types', 'personal_access')->value('id');

        // Scope-less, from an MCP client: still refused on REST and not usable on MCP.
        $scopeless = new AccessToken(['oauth_client_id' => $clientId, 'oauth_scopes' => []]);
        self::assertTrue(McpTokenUtil::isMcpToken($scopeless));
        self::assertFalse(McpTokenUtil::isUsableOnMcp($scopeless));

        // A REST personal access token is neither.
        $personal = new AccessToken(['oauth_client_id' => $personalClientId, 'oauth_scopes' => []]);
        self::assertFalse(McpTokenUtil::isMcpToken($personal));
        self::assertFalse(McpTokenUtil::isUsableOnMcp($personal));
    }

    /**
     * Revocations a sign-in left open on the consent page must not survive.
     *
     * @return array<string, array{0: string}>
     */
    public static function revocations(): array
    {
        return [
            'sign-out everywhere' => ['sign-out-all'],
            'a password change' => ['password'],
        ];
    }

    #[Test]
    #[DataProvider('revocations')]
    public function a_sign_in_left_on_the_consent_page_across_a_revocation_cannot_approve(string $revocation): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $consent = $this->signInToConsent($this->authorizationUrl($clientId, $this->pkcePair()['challenge']), $user->email);

        $this->travel(1)->seconds();
        $this->forgetAuthenticatedUsers();
        $this->freshRequestState();
        $restToken = $this->login($user->email);
        if ($revocation === 'sign-out-all') {
            $this->rest('POST', '/api/auth/sign-out-all', $restToken)->assertNoContent();
        } else {
            $this->rest('PUT', '/api/users/auth/password', $restToken, [
                'currentPassword' => 'password',
                'password' => 'a-new-password-1',
                'passwordConfirmation' => 'a-new-password-1',
            ])->assertNoContent();
        }

        $response = $this->decide($consent, $clientId);

        $response->assertForbidden();
        self::assertNull($response->headers->get('Location'));
        self::assertSame(0, DB::table('oauth_auth_codes')->where('user_id', $user->id)->where('revoked', false)->count());
    }

    #[Test]
    public function a_sign_in_older_than_the_window_cannot_approve(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerMcpClient();
        $consent = $this->signInToConsent($this->authorizationUrl($clientId, $this->pkcePair()['challenge']), $user->email);

        $this->travel(McpSignInUtil::SIGN_IN_WINDOW_MINUTES + 1)->minutes();

        $this->decide($consent, $clientId)->assertForbidden();
    }

    #[Test]
    public function a_code_or_refresh_token_is_claimed_by_exactly_one_redemption(): void
    {
        $tokens = $this->signInMcpClient(User::factory()->create()->email);
        $refreshTokenId = (string) DB::table('oauth_refresh_tokens')->where('revoked', false)->value('id');
        $repository = app(RefreshTokenRepository::class);

        self::assertInstanceOf(SingleUseRefreshTokenRepository::class, $repository);
        self::assertFalse($repository->isRefreshTokenRevoked($refreshTokenId));
        self::assertTrue($repository->isRefreshTokenRevoked($refreshTokenId));
        self::assertInstanceOf(SingleUseAuthCodeRepository::class, app(AuthCodeRepository::class));
        self::assertNotSame('', $tokens['access_token']);
    }

    #[Test]
    public function every_mcp_and_o_auth_route_is_rate_limited(): void
    {
        $this->app->make(Kernel::class);
        $router = app('router');
        $expected = [
            'api/mcp' => 'throttle:mcp',
            '.well-known/oauth-authorization-server' => 'throttle:oauth',
            '.well-known/oauth-protected-resource' => 'throttle:oauth',
            '.well-known/oauth-protected-resource/{path}' => 'throttle:oauth',
            'oauth/register' => 'throttle:oauth',
            'oauth/authorize' => 'throttle:oauth',
            'oauth/token' => 'throttle:oauth',
            'oauth/login' => 'throttle:oauth',
        ];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (! array_key_exists($route->uri(), $expected)) {
                continue;
            }
            $limiter = $route->getName() === 'mcp.oauth.login.submit' ? 'throttle:sign-in' : $expected[$route->uri()];
            self::assertContains($limiter, $route->gatherMiddleware(), "{$route->uri()} {$route->getName()}");
        }

        // The sign-in post shares REST sign-in's budget instead of the general OAuth one.
        $signIn = $router->getRoutes()->getByName('mcp.oauth.login.submit');
        self::assertContains('throttle:oauth', $signIn->excludedMiddleware());
    }
}
