<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuthFeatureTest extends TestCase
{
    private string $resource = '/api/auth';

    #[Test]
    public function test_sign_in(): void
    {
        $payload = [
            'identifier' => config('custom.sysad_email'),
            'password' => config('custom.sysad_password'),
        ];
        $response = $this->post("{$this->resource}/sign-in", $payload);

        $response->assertOk()->assertJsonStructure(['token', 'expiresIn']);
    }

    /**
     * The token carries the configured lifetime (read from the JWT: `travel()` does not move Passport's clock).
     */
    #[Test]
    public function sign_in_token_lives_for_the_configured_lifetime(): void
    {
        $lifetimeSeconds = config('custom.auth.token_ttl_minutes') * 60;

        $response = $this->post("{$this->resource}/sign-in", [
            'identifier' => config('custom.sysad_email'),
            'password' => config('custom.sysad_password'),
        ])->assertOk();

        // `exp` and `iat` are microsecond timestamps taken at slightly different instants while the
        // token is minted, so compare with a few seconds' tolerance — ample to tell the configured
        // lifetime from Passport's one-year default or the old 90 days.
        $claims = $this->decodeJwtClaims((string) $response->json('token'));
        self::assertEqualsWithDelta($lifetimeSeconds, $claims['exp'] - $claims['iat'], 5);

        $expiresIn = $response->json('expiresIn');
        self::assertIsInt($expiresIn, 'expiresIn is a number of seconds, not a string.');
        self::assertEqualsWithDelta($lifetimeSeconds, $expiresIn, 10);
    }

    /**
     * Sign-out-all ends every session of the caller — including the one that asked — and nobody
     * else's.
     */
    #[Test]
    public function sign_out_all_revokes_every_session_of_the_caller_only(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var User $otherUser */
        $otherUser = User::factory()->create();

        $firstToken = $this->freshLogin($user->email);
        $secondToken = $this->freshLogin($user->email);
        $otherToken = $this->freshLogin($otherUser->email);

        $this->forgetAuthenticatedUsers();
        $this->withToken($firstToken)->post("{$this->resource}/sign-out-all")
            ->assertNoContent();

        foreach ([$firstToken, $secondToken] as $revokedToken) {
            $this->forgetAuthenticatedUsers();
            $this->withToken($revokedToken)->get('/api/users/auth')->assertUnauthorized();
        }

        $this->forgetAuthenticatedUsers();
        $this->withToken($otherToken)->get('/api/users/auth')->assertOk();
    }

    #[Test]
    public function sign_out_all_requires_a_token(): void
    {
        $this->post("{$this->resource}/sign-out-all")->assertUnauthorized();
    }

    #[Test]
    public function test_sign_out(): void
    {
        $token = $this->loginSystemAdminUser();
        $response = $this->withToken($token)->post("{$this->resource}/sign-out");

        $response->assertNoContent();

        $this->forgetAuthenticatedUsers();
        $this->withToken($token)->postJson("{$this->resource}/sign-out")->assertUnauthorized();
    }

    /**
     * Only the Passport routes the MCP OAuth sign-in needs are registered (routes/oauth.php); Passport's own
     * route file stays off, so its device-code, token-refresh and management routes do not exist.
     */
    #[Test]
    public function only_the_passport_routes_the_mcp_sign_in_needs_are_registered(): void
    {
        $passportRoutes = collect(Route::getRoutes()->getRoutes())
            ->map(fn (RoutingRoute $route): string => (string) $route->getName())
            ->filter(fn (string $name): bool => Str::startsWith($name, 'passport.'))
            ->sort()
            ->values()
            ->all();

        self::assertSame([
            'passport.authorizations.approve',
            'passport.authorizations.authorize',
            'passport.authorizations.deny',
            'passport.token',
        ], $passportRoutes);

        $this->get('/oauth/device')->assertNotFound();
        $this->post('/oauth/token/refresh')->assertNotFound();
        $this->get('/oauth/tokens')->assertNotFound();
        $this->get('/oauth/clients')->assertNotFound();

        // The token endpoint now exists, but only the authorization-code and refresh grants of a registered
        // MCP client lead anywhere: no client here may use client_credentials.
        $client = DB::table('oauth_clients')->first();
        $this->post('/oauth/token', ['grant_type' => 'client_credentials', 'client_id' => $client->id, 'client_secret' => 'guess'])
            ->assertClientError()
            ->assertJsonMissingPath('access_token');
    }

    /**
     * The token sign-in issues authenticates without any Passport HTTP route, because createToken() and
     * the `api` guard never depended on them.
     */
    #[Test]
    public function sign_in_token_authenticates_without_passport_routes(): void
    {
        $token = $this->loginSystemAdminUser();

        $this->withToken($token)->get('/api/users/auth')->assertOk();
    }

    /**
     * Sign in afresh within one test.
     */
    private function freshLogin(string $email): string
    {
        $this->forgetAuthenticatedUsers();

        return $this->login($email);
    }

    /**
     * The claims of a JWT, read without verifying its signature — only the lifetime is inspected.
     *
     *
     * @return array<string, mixed>
     */
    private function decodeJwtClaims(string $jwt): array
    {
        $payload = explode('.', $jwt)[1] ?? '';

        return (array) json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    }

    #[Test]
    public function sign_in_is_rate_limited_per_account_and_ip(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $limit = (int) config('custom.rate_limits.sensitive');

        foreach (range(1, $limit + 1) as $attempt) {
            $this->postJson("{$this->resource}/sign-in", ['identifier' => 'someone@example.test', 'password' => 'wrong'])
                ->assertStatus($attempt <= $limit ? 422 : 429);
        }

        // Someone else on the same IP is not locked out.
        $this->postJson("{$this->resource}/sign-in", ['identifier' => 'someone-else@example.test', 'password' => 'wrong'])
            ->assertUnprocessable();
    }

    /**
     * Fail sign-in with a fresh identifier each time, from the given client address.
     *
     * @param  array<string, string>  $headers
     */
    private function failSignInWithDistinctIdentifiers(int $count, string $ip = '127.0.0.1', array $headers = []): void
    {
        foreach (range(1, $count) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson("{$this->resource}/sign-in", ['identifier' => "sprayed-{$attempt}-".Str::random(6).'@example.test', 'password' => 'Password1'], $headers)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['identifier' => 'These credentials do not match our records.']);
        }
    }

    #[Test]
    public function switching_identifiers_cannot_bypass_the_per_ip_sign_in_budget(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        config(['custom.rate_limits.sensitive' => 5, 'custom.rate_limits.sign_in_per_ip' => 3]);

        $this->failSignInWithDistinctIdentifiers(3);

        // A new identifier, which the per-account limit has never seen, is still refused.
        $this->postJson("{$this->resource}/sign-in", ['identifier' => 'one-more@example.test', 'password' => 'Password1'])
            ->assertStatus(429);

        // Another address has its own budget.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson("{$this->resource}/sign-in", ['identifier' => 'one-more@example.test', 'password' => 'Password1'])
            ->assertUnprocessable();
    }

    #[Test]
    public function an_untrusted_forwarded_for_header_cannot_reset_the_per_ip_budget(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        config(['custom.rate_limits.sensitive' => 5, 'custom.rate_limits.sign_in_per_ip' => 3, 'trustedproxy.proxies' => null]);

        $this->failSignInWithDistinctIdentifiers(3);

        $this->postJson("{$this->resource}/sign-in", ['identifier' => 'spoofer@example.test', 'password' => 'Password1'], ['X-Forwarded-For' => '198.51.100.'.random_int(1, 254)])
            ->assertStatus(429);
    }

    #[Test]
    public function behind_a_trusted_proxy_the_per_ip_budget_is_keyed_by_the_forwarded_client(): void
    {
        // The TRUST_ANY_PROXY shape: nginx unfiltered, the balancer at REMOTE_ADDR, the client in
        // X-Forwarded-For. '*' is the only non-null value config/trustedproxy.php produces.
        $this->withMiddleware(ThrottleRequests::class);
        config(['custom.rate_limits.sensitive' => 5, 'custom.rate_limits.sign_in_per_ip' => 3, 'trustedproxy.proxies' => '*']);

        $this->failSignInWithDistinctIdentifiers(3, '127.0.0.1', ['X-Forwarded-For' => '198.51.100.7']);

        $this->postJson("{$this->resource}/sign-in", ['identifier' => 'next@example.test', 'password' => 'Password1'], ['X-Forwarded-For' => '198.51.100.7'])
            ->assertStatus(429);
        // A different client behind the same proxy is not locked out.
        $this->postJson("{$this->resource}/sign-in", ['identifier' => 'next@example.test', 'password' => 'Password1'], ['X-Forwarded-For' => '198.51.100.8'])
            ->assertUnprocessable();
    }

    #[Test]
    public function with_proxies_listed_for_nginx_the_per_ip_budget_is_keyed_by_the_client_nginx_resolved(): void
    {
        // The TRUSTED_PROXIES shape: the base image's nginx has already put the client in
        // REMOTE_ADDR and passes no X-Forwarded-For, and Laravel trusts '*'. Trusting '*' must not
        // collapse clients into one bucket — each REMOTE_ADDR keeps its own budget.
        $this->withMiddleware(ThrottleRequests::class);
        config(['custom.rate_limits.sensitive' => 5, 'custom.rate_limits.sign_in_per_ip' => 3, 'trustedproxy.proxies' => '*']);

        $this->failSignInWithDistinctIdentifiers(3, '198.51.100.7');

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->postJson("{$this->resource}/sign-in", ['identifier' => 'next@example.test', 'password' => 'Password1'])
            ->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.8'])
            ->postJson("{$this->resource}/sign-in", ['identifier' => 'next@example.test', 'password' => 'Password1'])
            ->assertUnprocessable();
    }

    #[Test]
    public function the_rate_limit_headers_describe_the_per_account_budget(): void
    {
        // With two limits the headers must show the one closest to refusing, which for one person is per account.
        $this->withMiddleware(ThrottleRequests::class);

        $response = $this->postJson("{$this->resource}/sign-in", ['identifier' => 'headers@example.test', 'password' => 'Password1'])->assertUnprocessable();

        self::assertSame((string) config('custom.rate_limits.sensitive'), $response->headers->get('X-RateLimit-Limit'));
        self::assertSame((string) (config('custom.rate_limits.sensitive') - 1), $response->headers->get('X-RateLimit-Remaining'));
    }

    #[Test]
    public function a_non_string_identifier_is_a_validation_error_even_when_throttled(): void
    {
        // The limiter reads the identifier before validation runs; casting an array used to 500 here.
        $this->withMiddleware(ThrottleRequests::class);

        $this->postJson("{$this->resource}/sign-in", ['identifier' => ['someone@example.test'], 'password' => 'Password1'])
            ->assertUnprocessable();
    }

    #[Test]
    public function an_unverified_account_is_refused_with_the_right_password(): void
    {
        /** @var User $user */
        $user = User::factory()->unverified()->create();

        $this->postJson("{$this->resource}/sign-in", ['identifier' => $user->email, 'password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Your email address is not verified.');
        self::assertFalse(DB::table('oauth_access_tokens')->where('user_id', $user->id)->exists());
    }

    #[Test]
    public function an_unverified_account_with_a_wrong_password_gets_the_generic_answer(): void
    {
        /** @var User $user */
        $user = User::factory()->unverified()->create();

        $this->postJson("{$this->resource}/sign-in", ['identifier' => $user->email, 'password' => 'wrong-password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['identifier' => __('auth.failed')]);
    }
}
