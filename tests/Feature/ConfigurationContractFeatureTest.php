<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\RestrictApiDocsAccess;
use App\Models\User;
use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Laravel\Boost\Install\Agents\ClaudeCode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Pins the configuration decisions that keep this template deployable on any
 * provider — and the security defaults that are easy to relax by accident.
 *
 * These assert on CONFIGURATION rather than behaviour on purpose. Each one
 * describes a setting whose wrong value produces no error, no failing request and
 * no log line, which is exactly the class of problem a test suite otherwise
 * cannot see.
 *
 * The container-level half of this contract — that a runtime-injected DB_HOST is
 * actually honoured by the built image — cannot be proven in-process, because the
 * suite never loads a config cache. It is asserted in the `docker` job of
 * .github/workflows/test.yml against the real image.
 */
class ConfigurationContractFeatureTest extends TestCase
{
    #[Test]
    public function boost_writes_claude_codes_guidelines_to_agents_md_never_into_claude_md(): void
    {
        $claudeMd = (string) file_get_contents(base_path('CLAUDE.md'));

        $this->assertSame('AGENTS.md', $this->app->make(ClaudeCode::class)->guidelinesPath());
        $this->assertStringContainsString('@AGENTS.md', $claudeMd);
        $this->assertStringNotContainsString('<laravel-boost-guidelines>', $claudeMd);
    }

    #[Test]
    public function the_configuration_check_command_passes(): void
    {
        // The command that docker/entrypoint.sh runs before starting the api and
        // worker runtimes. If it fails here, a container will refuse to boot.
        self::assertSame(0, Artisan::call('app:check-config'));
    }

    #[Test]
    public function the_horizon_dashboard_gate_denies_by_default_and_allows_only_configured_emails(): void
    {
        // Exercises the GATE, not the config value behind it. The dashboard shows
        // failed-job payloads, which carry whatever the job was handed.
        $user = User::factory()->create();

        config()->set('custom.horizon_dashboard_emails', []);
        self::assertTrue(Gate::forUser($user)->denies('viewHorizon'));

        config()->set('custom.horizon_dashboard_emails', ['someone-else@example.com']);
        self::assertTrue(Gate::forUser($user)->denies('viewHorizon'));

        config()->set('custom.horizon_dashboard_emails', [$user->email]);
        self::assertTrue(Gate::forUser($user)->allows('viewHorizon'));
    }

    #[Test]
    public function the_committed_defaults_are_safe_regardless_of_the_test_environment(): void
    {
        // Asserts the COMMITTED defaults, not whatever .env.testing happens to
        // set. The previous versions of these read the test environment's value,
        // so they would have stayed green if the shipped default were changed to
        // something unsafe.
        $this->withEnv('DB_CONNECTION', null, function (): void {
            $config = require config_path('database.php');

            self::assertSame('pgsql', $config['default']);
        });

        $this->withEnv('HORIZON_DASHBOARD_EMAILS', null, function (): void {
            $config = require config_path('custom.php');

            self::assertSame([], $config['horizon_dashboard_emails'], 'The dashboard must deny everyone until explicitly configured.');
        });

        $this->withEnvs(['TRUSTED_PROXIES' => null, 'TRUST_ANY_PROXY' => null], function (): void {
            $config = require config_path('trustedproxy.php');

            self::assertNull($config['proxies'], 'No proxy may be trusted by default.');
        });
    }

    #[Test]
    public function sign_in_sessions_default_to_thirty_days(): void
    {
        // The committed default, read with the variable unset — not whatever the
        // test environment sets — so raising it cannot pass unnoticed.
        $this->withEnv('AUTH_TOKEN_TTL_MINUTES', null, function (): void {
            $config = require config_path('custom.php');
            $minutes = (int) $config['auth']['token_ttl_minutes'];

            self::assertSame(43200, $minutes, 'Sign-in sessions default to 30 days.');
        });

        // An uncommented but empty line falls back to the default too.
        $this->withEnv('AUTH_TOKEN_TTL_MINUTES', '', function (): void {
            $config = require config_path('custom.php');

            self::assertSame(43200, $config['auth']['token_ttl_minutes']);
        });
    }

    #[Test]
    public function email_links_expire_after_an_hour(): void
    {
        // Sign-up verification and email change confirmation share this one setting.
        self::assertSame(60, (require config_path('auth.php'))['verification']['expire']);
    }

    #[Test]
    public function the_sign_in_budget_per_address_defaults_to_thirty_per_minute(): void
    {
        // The committed default, read with the variable unset, so loosening it cannot pass unnoticed.
        $this->withEnv('RATE_LIMIT_SIGN_IN_PER_IP', null, function (): void {
            $config = require config_path('custom.php');

            self::assertSame(30, $config['rate_limits']['sign_in_per_ip']);
        });
    }

    #[Test]
    public function expired_and_revoked_tokens_are_purged_daily_on_one_server(): void
    {
        // Every sign-in adds a token row and nothing else removes one.
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'passport:purge'));

        self::assertCount(1, $events, 'passport:purge must be scheduled exactly once.');

        /** @var Event $purge */
        $purge = $events->first();
        self::assertSame('0 0 * * *', $purge->expression);
        self::assertTrue($purge->onOneServer, 'The purge is global; once per run, not once per replica.');
        self::assertTrue($purge->withoutOverlapping);
    }

    #[Test]
    public function postgres_defaults_to_a_refusing_ssl_mode(): void
    {
        // `prefer` — libpq's default, and Laravel's stock value — negotiates TLS
        // and SILENTLY falls back to plaintext, so a downgraded connection leaves
        // no trace anywhere. The template's default must refuse instead.
        //
        // The DEFAULT is what matters here, so DB_SSLMODE is unset for the
        // assertion; .env.testing sets `disable` because the local test database
        // is a container on a private network with no TLS configured.
        $this->withEnv('DB_SSLMODE', null, function (): void {
            $config = require config_path('database.php');

            self::assertSame(
                'require',
                $config['connections']['pgsql']['sslmode'],
                'With DB_SSLMODE unset the connection must refuse plaintext, not silently downgrade.'
            );
        });
    }

    #[Test]
    public function database_connections_are_time_bounded(): void
    {
        // Without a connect timeout an unreachable database blocks every php-fpm
        // worker until the OS gives up, turning a database problem into a total
        // outage.
        $options = config('database.connections.pgsql.options');

        self::assertArrayHasKey(\PDO::ATTR_TIMEOUT, $options);
        self::assertGreaterThan(0, $options[\PDO::ATTR_TIMEOUT]);
    }

    #[Test]
    public function persistent_database_connections_are_off_by_default(): void
    {
        // Persistent connections are held per PHP worker process, so the server
        // sees (replicas x workers) connections whether or not they are in use.
        self::assertArrayNotHasKey(\PDO::ATTR_PERSISTENT, config('database.connections.pgsql.options'));
    }

    #[Test]
    public function redis_tls_enforces_peer_verification(): void
    {
        // TLS without verification stops a passive listener and nothing else,
        // which is not the threat model that justifies running Redis over TLS.
        // Rebuilt with TLS on, since the suite runs against a plaintext Redis.
        $this->withEnv('REDIS_TLS_ENABLED', 'true', function (): void {
            $config = require config_path('database.php');
            $connection = $config['redis']['default'];

            self::assertSame('tls', $connection['scheme']);
            self::assertTrue($connection['context']['ssl']['verify_peer']);
            self::assertTrue($connection['context']['ssl']['verify_peer_name']);
        });
    }

    #[Test]
    public function plain_redis_carries_no_transport_security_settings(): void
    {
        // The local-development shape, and the baseline the cases below differ
        // from. TLS off must leave the connection a plain tcp one: a stray
        // `scheme` or `context` key here would make phpredis attempt a TLS
        // handshake against a plaintext container and fail at connect time.
        $this->withEnvs(['REDIS_TLS_ENABLED' => 'false'], function (): void {
            $connection = $this->rebuildRedisConnection();

            self::assertArrayNotHasKey('scheme', $connection);
            self::assertArrayNotHasKey('context', $connection);
            // Bounded even in the plain case: a hung Redis must surface as a
            // failed request, not as a parked php-fpm worker.
            self::assertGreaterThan(0, $connection['timeout']);
            self::assertGreaterThan(0, $connection['read_timeout']);
        });
    }

    #[Test]
    public function authenticated_redis_passes_both_credentials_through(): void
    {
        // A managed endpoint typically issues an ACL username as well as a
        // password. Dropping the username silently downgrades the connection to
        // the `default` ACL user, which on a properly configured server has no
        // permissions — an authentication failure blamed on the password.
        $this->withEnvs([
            'REDIS_USERNAME' => 'app-user',
            'REDIS_PASSWORD' => 'app-secret',
        ], function (): void {
            $connection = $this->rebuildRedisConnection();

            self::assertSame('app-user', $connection['username']);
            self::assertSame('app-secret', $connection['password']);
        });
    }

    #[Test]
    public function redis_tls_without_a_custom_ca_verifies_against_the_system_trust_store(): void
    {
        // The managed-service case: a publicly trusted certificate and no CA to
        // supply. `cafile` must then be ABSENT rather than present-and-empty —
        // an empty cafile is not "use the system store", it is a path that fails
        // to open, and the connection dies with an opaque SSL error.
        $this->withEnvs(['REDIS_TLS_ENABLED' => 'true', 'REDIS_TLS_CA' => null], function (): void {
            $ssl = $this->rebuildRedisConnection()['context']['ssl'];

            self::assertArrayNotHasKey('cafile', $ssl);
            self::assertTrue($ssl['verify_peer']);
            self::assertTrue($ssl['verify_peer_name']);
        });
    }

    #[Test]
    public function redis_tls_accepts_a_private_ca_and_a_client_certificate(): void
    {
        // The private-CA case is the one people disable verification for. It is
        // supported properly instead: supply the CA, keep verification on.
        // REDIS_TLS_CERT/KEY cover an endpoint requiring mutual TLS.
        $this->withEnvs([
            'REDIS_TLS_ENABLED' => 'true',
            'REDIS_TLS_CA' => '/etc/ssl/certs/private-ca.pem',
            'REDIS_TLS_CERT' => '/etc/ssl/certs/client.pem',
            'REDIS_TLS_KEY' => '/etc/ssl/private/client.key',
        ], function (): void {
            $ssl = $this->rebuildRedisConnection()['context']['ssl'];

            self::assertSame('/etc/ssl/certs/private-ca.pem', $ssl['cafile']);
            self::assertSame('/etc/ssl/certs/client.pem', $ssl['local_cert']);
            self::assertSame('/etc/ssl/private/client.key', $ssl['local_pk']);
            self::assertTrue($ssl['verify_peer']);
        });
    }

    #[Test]
    public function no_environment_variable_can_weaken_redis_peer_verification(): void
    {
        // The insecure escape hatch must not exist. Its usual shape is an
        // environment variable someone sets "just for now" during an incident and
        // nobody ever unsets, so the guarantee has to be that no value of any
        // variable produces verify_peer => false.
        $this->withEnvs([
            'REDIS_TLS_ENABLED' => 'true',
            // Plausible names for the knob this template deliberately lacks.
            'REDIS_TLS_INSECURE' => 'true',
            'REDIS_TLS_VERIFY_PEER' => 'false',
            'REDIS_VERIFY_PEER' => '0',
        ], function (): void {
            $ssl = $this->rebuildRedisConnection()['context']['ssl'];

            self::assertTrue($ssl['verify_peer']);
            self::assertTrue($ssl['verify_peer_name']);
        });

        // And the source carries no such branch, so the assertion above cannot
        // pass merely because the variable names guessed here are the wrong ones.
        $source = file_get_contents(config_path('database.php'));

        self::assertStringNotContainsString("'verify_peer' => false", $source);
        self::assertStringNotContainsString("'verify_peer_name' => false", $source);
    }

    #[Test]
    public function every_redis_consumer_shares_one_connection_definition(): void
    {
        // Cache, queue, Horizon, locks and rate limiting must not be able to
        // drift apart in transport security. Configuring one and forgetting
        // another is the failure the shared factory removes.
        $default = config('database.redis.default');
        $cache = config('database.redis.cache');

        self::assertSame($default['host'], $cache['host']);
        self::assertSame($default['scheme'] ?? 'tcp', $cache['scheme'] ?? 'tcp');
        // Separate logical databases, so `cache:clear` cannot wipe queued jobs.
        self::assertNotSame($default['database'], $cache['database']);

        self::assertSame('default', config('horizon.use'));
        self::assertSame('default', config('queue.connections.redis.connection'));
    }

    #[Test]
    public function the_horizon_timeout_stays_below_the_queue_retry_window(): void
    {
        // If the worker timeout meets or exceeds retry_after, the queue hands the
        // job to a second worker while the first is still running it, and the job
        // executes twice concurrently.
        self::assertLessThan(
            (int) config('queue.connections.redis.retry_after'),
            (int) config('horizon.defaults.supervisor-1.timeout')
        );
    }

    #[Test]
    public function horizon_process_counts_are_environment_driven(): void
    {
        // Worker concurrency is a deployment decision. Hard-coding it means a
        // fork edits committed config — a code change and a release — to scale.
        self::assertSame(5, (int) config('horizon.defaults.supervisor-1.maxProcesses'));

        $this->withEnv('HORIZON_MAX_PROCESSES', '17', function (): void {
            $config = require config_path('horizon.php');

            self::assertSame(17, $config['defaults']['supervisor-1']['maxProcesses']);
        });
    }

    #[Test]
    public function horizon_does_not_terminate_before_its_workers_drain(): void
    {
        // Fast termination bets on the old process being allowed to finish. In a
        // container the platform SIGKILLs after the grace period, so returning
        // early just means the kill lands mid-job.
        self::assertFalse(config('horizon.fast_termination'));
    }

    #[Test]
    public function trusted_proxies_use_the_frameworks_own_config_hook(): void
    {
        // Laravel's TrustProxies middleware falls back to
        // `config('trustedproxy.proxies')`. This asserts the template feeds that
        // hook rather than pushing a value in from a service provider.
        self::assertTrue(
            file_exists(config_path('trustedproxy.php')),
            'config/trustedproxy.php is the key TrustProxies reads; the name is not arbitrary.'
        );
    }

    #[Test]
    public function laravel_believes_what_the_base_images_nginx_passes_once_a_proxy_is_listed(): void
    {
        // TRUSTED_PROXIES is the base image's nginx setting (comma-separated).
        // nginx resolves the client into REMOTE_ADDR and strips forwarded headers
        // from everyone but the listed proxy, so REMOTE_ADDR is the CLIENT and no
        // address list here could match it: Laravel must trust '*', or HTTPS
        // detection behind the edge silently fails.
        $this->withEnvs(['TRUSTED_PROXIES' => '10.0.1.0/24,192.168.1.7', 'TRUST_ANY_PROXY' => null], function (): void {
            $config = require config_path('trustedproxy.php');

            self::assertSame('*', $config['proxies']);
        });
    }

    #[Test]
    public function trust_any_proxy_is_an_explicit_opt_in_of_its_own(): void
    {
        // The managed-platform case: the balancer's address is unknowable, so
        // nginx is left unfiltered and Laravel believes every peer. It must be
        // asked for by name, and "false" must mean false.
        $this->withEnvs(['TRUSTED_PROXIES' => null, 'TRUST_ANY_PROXY' => 'true'], function (): void {
            $config = require config_path('trustedproxy.php');

            self::assertSame('*', $config['proxies']);
        });

        $this->withEnvs(['TRUSTED_PROXIES' => null, 'TRUST_ANY_PROXY' => 'false'], function (): void {
            $config = require config_path('trustedproxy.php');

            self::assertNull($config['proxies']);
        });
    }

    #[Test]
    public function x_forwarded_host_is_never_trusted(): void
    {
        // Trusting it lets a client choose the host Laravel believes it serves,
        // which poisons every generated absolute URL — reset links, verification
        // links and signed URLs — while the signature stays valid.
        $headers = (new \ReflectionClass(TrustProxies::class))
            ->getStaticPropertyValue('alwaysTrustHeaders');

        self::assertIsInt($headers, 'bootstrap/app.php must pin the trusted header set.');
        self::assertSame(0, $headers & Request::HEADER_X_FORWARDED_HOST);
        self::assertSame(0, $headers & Request::HEADER_X_FORWARDED_PREFIX);
        self::assertNotSame(0, $headers & Request::HEADER_X_FORWARDED_PROTO);
    }

    #[Test]
    public function passport_keys_are_injectable_from_the_environment(): void
    {
        // Key STABILITY is the deployment requirement: a pair generated per
        // container means a token minted by one replica fails on the next, and a
        // redeploy signs everyone out. So the config must read the environment
        // rather than only the container's filesystem.
        $escaped = '-----BEGIN RSA PRIVATE KEY-----\nMIIEow==\n-----END RSA PRIVATE KEY-----';

        $this->withEnv('PASSPORT_PRIVATE_KEY', $escaped, function () use ($escaped): void {
            $config = require config_path('passport.php');

            self::assertSame($escaped, $config['private_key']);
        });

        // NOTE: the "\n"-escaped form that most secret stores force is un-escaped
        // by PASSPORT ITSELF, in PassportServiceProvider::makeCryptKey. This
        // config deliberately passes the raw value straight through — a
        // normalising closure here would only duplicate the framework.
    }

    #[Test]
    public function the_production_log_channel_writes_to_the_container_stream(): void
    {
        // A file inside an ephemeral container filesystem is written, rotated and
        // then thrown away with the container that produced it.
        self::assertSame('php://stderr', config('logging.channels.stderr.handler_with.stream'));
    }

    #[Test]
    public function signed_urls_are_short_lived(): void
    {
        // A signed URL is a bearer credential for one object, routinely pasted
        // into chat and logged by intermediaries.
        $ttl = (int) config('custom.storage.temporary_url_ttl');

        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(60, $ttl);
    }

    #[Test]
    public function every_disk_except_public_stores_objects_privately(): void
    {
        // An object store is unforgiving here: a bucket serving publicly readable
        // objects has no second gate behind it, and nothing inside the
        // application can tell that the last upload became world-readable. The
        // `public` disk is the single deliberate exception — it is the local disk
        // behind the storage symlink, for assets that are meant to be public.
        //
        // Asserted on the SHIPPED file rather than the resolved config, so a fork
        // that sets `visibility => public` on s3 or gcs fails here even if its
        // environment never selects that disk.
        $disks = (require config_path('filesystems.php'))['disks'];

        foreach ($disks as $name => $disk) {
            if ($name === 'public') {
                self::assertSame('public', $disk['visibility']);

                continue;
            }

            self::assertSame(
                'private',
                $disk['visibility'] ?? 'private',
                "Disk [{$name}] must store objects privately; the application hands out short-lived signed URLs instead."
            );
        }
    }

    #[Test]
    public function no_storage_disk_requires_static_credentials(): void
    {
        // Workload identity is the recommended production posture: with the
        // key/secret and key-file variables unset, each SDK falls back to its
        // ambient credential chain — an attached role or managed identity, with
        // no long-lived secret to distribute or rotate. A committed default that
        // filled these in would force static keys back into every deployment.
        $this->withEnvs([
            'AWS_ACCESS_KEY_ID' => null,
            'AWS_SECRET_ACCESS_KEY' => null,
            'GOOGLE_CLOUD_KEY_FILE' => null,
        ], function (): void {
            $disks = (require config_path('filesystems.php'))['disks'];

            self::assertNull($disks['s3']['key']);
            self::assertNull($disks['s3']['secret']);
            self::assertNull($disks['gcs']['key_file_path']);
        });
    }

    #[Test]
    public function queue_bookkeeping_uses_the_applications_own_database(): void
    {
        // Laravel's stock fallback here is `sqlite`. With DB_CONNECTION unset
        // that split the application (pgsql) from its batch and failed-job
        // bookkeeping (a SQLite file inside the container), so the first failed
        // job would be recorded somewhere nobody looks — or fail inside the
        // failure handler.
        $this->withEnvs(['DB_CONNECTION' => null], function (): void {
            $queue = require config_path('queue.php');
            $database = require config_path('database.php');

            self::assertSame($database['default'], $queue['failed']['database']);
            self::assertSame($database['default'], $queue['batching']['database']);
        });
    }

    #[Test]
    public function the_local_disk_can_issue_temporary_urls(): void
    {
        // Without `serve`, temporaryUrl() throws on a local disk, so the
        // development path diverges from the production one — which means the
        // production path is never exercised until it is in production.
        self::assertTrue(config('filesystems.disks.local.serve'));
    }

    #[Test]
    public function api_documentation_stays_restricted(): void
    {
        // The generated OpenAPI document describes every endpoint, including the
        // administrative ones, and marks which of them answer without a token.
        //
        // This asserts the WIRING only — that the gate is still attached, and
        // still ahead of nothing that could bypass it. The rules it enforces are
        // exercised over HTTP in ApiDocsAccessFeatureTest.
        $middleware = config('scramble.middleware');

        self::assertContains(RestrictApiDocsAccess::class, $middleware);

        // Scramble's own gate defers to a `viewApiDocs` gate that can never pass
        // here (no session login), so leaving it attached would be misleading
        // about where the decision is actually made.
        self::assertNotContains(RestrictedDocsAccess::class, $middleware);

        // The limiter must run BEFORE the gate: middleware after a rejection
        // never runs, so the reverse order leaves credential guesses uncounted.
        self::assertLessThan(
            array_search(RestrictApiDocsAccess::class, $middleware, true),
            array_search('throttle:api-docs', $middleware, true)
        );
    }

    #[Test]
    public function the_api_documentation_credential_is_unset_by_default(): void
    {
        // Asserts the COMMITTED defaults, not the test environment's values. A
        // fork that inherits an enabled flag or a shipped credential would
        // publish its whole contract on the first deployment that is not local.
        $config = require config_path('custom.php');

        self::assertFalse($config['api_docs']['enabled']);
        self::assertEmpty($config['api_docs']['username']);
        self::assertEmpty($config['api_docs']['password']);
    }

    #[Test]
    public function sessions_are_serialized_as_json(): void
    {
        // PHP serialization turns a leaked APP_KEY into code execution through gadget
        // chains in a forged session payload; JSON cannot carry an object.
        self::assertSame('json', config('session.serialization'));
    }

    #[Test]
    public function mail_transport_security_is_set_by_scheme(): void
    {
        // Laravel's mailer reads `scheme` only; an `encryption` key is silently ignored,
        // so a fork setting MAIL_ENCRYPTION=tls would believe it had TLS it did not ask for.
        $smtp = config('mail.mailers.smtp');

        self::assertArrayHasKey('scheme', $smtp);
        self::assertArrayNotHasKey('encryption', $smtp);
    }

    #[Test]
    public function the_local_disk_is_rooted_outside_the_public_storage_folder(): void
    {
        self::assertSame(storage_path('app/private'), config('filesystems.disks.local.root'));
        self::assertTrue(config('filesystems.disks.local.throw'), 'A failed write must raise, not return false.');
    }

    #[Test]
    public function shared_store_key_prefixes_default_to_the_application_name(): void
    {
        // Two applications on one Redis or one cookie domain must not read each other's
        // keys. The committed defaults are derived from APP_NAME (the upstream scheme).
        $this->withEnvs(['APP_NAME' => 'Acme Api', 'CACHE_PREFIX' => null, 'REDIS_PREFIX' => null, 'SESSION_COOKIE' => null], function (): void {
            $cache = require config_path('cache.php');
            $database = require config_path('database.php');
            $session = require config_path('session.php');

            self::assertSame('acme-api-cache-', $cache['prefix']);
            self::assertSame('acme-api-database-', $database['redis']['options']['prefix']);
            self::assertSame('acme-api-session', $session['cookie']);
        });
    }

    /**
     * Run a callback with one environment variable temporarily set, then restore
     * whatever was there before.
     *
     * All THREE stores are written, and that is the point. phpdotenv's repository
     * consults its adapters in order — $_SERVER before $_ENV — so setting only
     * $_ENV is silently ignored for any key that .env has already written into
     * $_SERVER, and the test reads the ORIGINAL value while appearing to override
     * it. That produced a confusing false failure before this helper existed.
     *
     * @param  string|null  $value  - null unsets the variable for the duration
     */
    private function withEnv(string $key, ?string $value, callable $callback): void
    {
        $original = $_SERVER[$key] ?? $_ENV[$key] ?? null;

        $apply = static function (?string $newValue) use ($key): void {
            if ($newValue === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);

                return;
            }

            putenv($key.'='.$newValue);
            $_ENV[$key] = $newValue;
            $_SERVER[$key] = $newValue;
        };

        $apply($value);

        try {
            $callback();
        } finally {
            $apply($original === null ? null : (string) $original);
        }
    }

    /**
     * The same, for several variables at once.
     *
     * Redis TLS is only meaningful as a COMBINATION — enabled plus a CA, enabled
     * plus a client certificate — so asserting on one variable at a time would
     * not describe any configuration a deployment actually uses.
     *
     * @param  array<string, string|null>  $variables  - null unsets that variable for the duration
     */
    private function withEnvs(array $variables, callable $callback): void
    {
        if (empty($variables)) {
            $callback();

            return;
        }

        $key = array_key_first($variables);
        $value = $variables[$key];
        unset($variables[$key]);

        // Nested rather than looped, so every variable is restored by the same
        // `finally` that set it even when the callback throws.
        $this->withEnv($key, $value, function () use ($variables, $callback): void {
            $this->withEnvs($variables, $callback);
        });
    }

    /**
     * Re-evaluate config/database.php against the environment currently in place
     * and return the default Redis connection it produces.
     *
     * The connection array is built by a closure at config LOAD time, so the
     * already-booted application's `config('database.redis.default')` reflects
     * the test environment and nothing else. Re-requiring the file is what makes
     * a TLS or credential variable observable at all.
     *
     * @return array<string, mixed>
     */
    private function rebuildRedisConnection(): array
    {
        return (require config_path('database.php'))['redis']['default'];
    }
}
