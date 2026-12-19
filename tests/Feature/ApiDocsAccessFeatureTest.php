<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Covers App\Http\Middleware\RestrictApiDocsAccess, which gates both Scramble routes.
 *
 * The OpenAPI document is the one artefact that describes the whole API in one place — every
 * endpoint, every parameter, and (via the `security_strategy` in config/scramble.php) exactly which
 * routes answer without a token. Whether it is reachable is a security decision, so the rules are
 * pinned here rather than left to whoever next edits the config.
 *
 * The suite runs with APP_ENV=testing, which is neither `local` nor `production`, so by default
 * these exercise the same branch a staging or review-app deployment takes. The `local` and
 * `production` branches are reached by overriding the detected environment for one test.
 *
 * The rate limiter in front of the gate is not asserted here: Tests\TestCase disables
 * ThrottleRequests for the whole suite so parallel runs do not collide.
 */
class ApiDocsAccessFeatureTest extends TestCase
{
    /**
     * The docs UI route.
     */
    private string $uiRoute = '/docs/api';

    /**
     * The generated OpenAPI document route.
     */
    private string $documentRoute = '/docs/api.json';

    /**
     * The configured username used across these tests.
     */
    private string $username = 'docs-reader';

    /**
     * The configured password used across these tests.
     */
    private string $password = 'correct-horse-battery-staple';

    /**
     * Turn the docs on with a known credential, as a configured staging environment would be.
     */
    private function enableDocs(): void
    {
        config([
            'custom.api_docs.enabled' => true,
            'custom.api_docs.username' => $this->username,
            'custom.api_docs.password' => $this->password,
        ]);
    }

    /**
     * Pretend the application booted in the given environment.
     */
    private function setEnvironment(string $environment): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);
    }

    /**
     * Build an HTTP Basic Authorization header.
     *
     *
     * @return array<string, string>
     */
    private function basicAuth(string $username, string $password): array
    {
        return ['Authorization' => 'Basic '.base64_encode($username.':'.$password)];
    }

    #[Test]
    public function a_deployed_environment_denies_the_docs_until_they_are_deliberately_enabled(): void
    {
        // The shipped default. Nothing an operator forgets to set can open this.
        config(['custom.api_docs.enabled' => false]);

        $this->get($this->uiRoute)->assertForbidden();
        $this->get($this->documentRoute)->assertForbidden();
    }

    #[Test]
    public function an_enabled_flag_with_no_credential_still_denies(): void
    {
        // The failure this guards against: an environment that sets the flag and forgets the
        // credential must not accept the empty username and password a bare request carries.
        config([
            'custom.api_docs.enabled' => true,
            'custom.api_docs.username' => null,
            'custom.api_docs.password' => null,
        ]);

        $this->get($this->uiRoute)->assertForbidden();
    }

    #[Test]
    public function half_a_configured_credential_is_treated_as_no_credential(): void
    {
        config([
            'custom.api_docs.enabled' => true,
            'custom.api_docs.username' => $this->username,
            'custom.api_docs.password' => '',
        ]);

        $this->get($this->uiRoute)->assertForbidden();
    }

    #[Test]
    public function an_enabled_environment_challenges_a_request_that_carries_no_credential(): void
    {
        $this->enableDocs();

        $response = $this->get($this->uiRoute);

        $response->assertUnauthorized();

        // The header is what turns the 401 into the browser's own login prompt, and what makes the
        // UI's fetch of the JSON document authenticate without prompting a second time.
        self::assertStringStartsWith(
            'Basic realm="API Docs"',
            (string) $response->headers->get('WWW-Authenticate')
        );
    }

    #[Test]
    public function a_wrong_password_is_rejected(): void
    {
        $this->enableDocs();

        $this->get($this->uiRoute, $this->basicAuth($this->username, 'wrong-password'))
            ->assertUnauthorized();
    }

    #[Test]
    public function a_wrong_username_is_rejected(): void
    {
        $this->enableDocs();

        $this->get($this->uiRoute, $this->basicAuth('someone-else', $this->password))
            ->assertUnauthorized();
    }

    #[Test]
    public function the_correct_credential_opens_both_routes(): void
    {
        // Scramble applies one middleware array to both routes, so this also pins that the JSON
        // document — the half that actually carries the contract — is gated identically.
        $this->enableDocs();

        $this->get($this->uiRoute, $this->basicAuth($this->username, $this->password))->assertOk();
        $this->get($this->documentRoute, $this->basicAuth($this->username, $this->password))->assertOk();
    }

    #[Test]
    public function production_denies_even_with_the_flag_on_and_the_correct_credential(): void
    {
        // The rule that makes a leaked staging credential worthless. Production is not a
        // configuration decision, so no combination of settings reaches the document there.
        $this->enableDocs();
        $this->setEnvironment('production');

        $this->get($this->uiRoute, $this->basicAuth($this->username, $this->password))
            ->assertForbidden();
        $this->get($this->documentRoute, $this->basicAuth($this->username, $this->password))
            ->assertForbidden();
    }

    #[Test]
    public function local_is_open_without_any_credential(): void
    {
        // Day-to-day development sees no prompt, and needs no settings to see none.
        config(['custom.api_docs.enabled' => false]);
        $this->setEnvironment('local');

        $this->get($this->uiRoute)->assertOk();
    }
}
