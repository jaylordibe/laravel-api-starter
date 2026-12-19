<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Test;
use SplFileInfo;
use Tests\TestCase;

/**
 * Runs app:generate-resource against a throwaway application tree, never against this repository.
 */
class GenerateResourceCommandFeatureTest extends TestCase
{
    private string $basePath;

    /**
     * This repository's root, captured before the base path is pointed at the throwaway tree.
     */
    private string $repositoryPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repositoryPath = base_path();
        $this->basePath = sys_get_temp_dir().'/generate-resource-'.bin2hex(random_bytes(6));
        File::copyDirectory("{$this->repositoryPath}/stubs/resource", "{$this->basePath}/stubs/resource");
        File::ensureDirectoryExists("{$this->basePath}/app/Constants");
        File::put(
            "{$this->basePath}/app/Constants/DatabaseTableConstant.php",
            "<?php\n\nnamespace App\\Constants;\n\nclass DatabaseTableConstant\n{\n\n    const string USERS = 'users';\n\n}\n"
        );
        File::ensureDirectoryExists("{$this->basePath}/app/Enums");
        File::put(
            "{$this->basePath}/app/Enums/UserPermission.php",
            "<?php\n\nnamespace App\\Enums;\n\nenum UserPermission: string\n{\n\n    case CREATE_USER = 'create_user';\n    case READ_ACTIVITY_LOG = 'read_activity_log';\n\n    public static function getApiGuardName(): string\n    {\n        return 'api';\n    }\n\n}\n"
        );
        $this->app->setBasePath($this->basePath);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->basePath);

        parent::tearDown();
    }

    private function writeRoutes(?string $contents = null): void
    {
        File::ensureDirectoryExists("{$this->basePath}/routes");
        // The comment's "because" must never be taken for an import, and the public group
        // after the authenticated one must never receive the routes.
        File::put(
            "{$this->basePath}/routes/api.php",
            $contents ?? "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::middleware(['auth:api', 'throttle:api'])->group(function () {\n    // Not cached, because tokens rotate.\n    Route::get('/ping', fn () => 'pong');\n});\n\n// Public\nRoute::middleware(['throttle:public'])->group(function () {\n    Route::get('/health', fn () => 'ok');\n});\n"
        );
    }

    private function writePermissions(string $cases): void
    {
        File::put(
            "{$this->basePath}/app/Enums/UserPermission.php",
            "<?php\n\nnamespace App\\Enums;\n\nenum UserPermission: string\n{\n\n{$cases}\n    public static function getApiGuardName(): string\n    {\n        return 'api';\n    }\n\n}\n"
        );
    }

    private function assertValidPhp(string $path): void
    {
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));
    }

    #[Test]
    public function test_a_run_generates_every_layer_the_constant_and_the_routes(): void
    {
        $this->writeRoutes();

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        $this->assertFileExists("{$this->basePath}/app/Models/AppVersion.php");
        $this->assertFileExists("{$this->basePath}/tests/Feature/AppVersionFeatureTest.php");

        foreach (['CreateAppVersionRequest', 'UpdateAppVersionRequest', 'AppVersionFilterRequest'] as $request) {
            $this->assertFileExists("{$this->basePath}/app/Http/Requests/{$request}.php");
        }
        $this->assertCount(1, File::glob("{$this->basePath}/database/migrations/*_create_app_versions_table.php"));
        $this->assertStringContainsString(
            "const string APP_VERSIONS = 'app_versions';",
            File::get("{$this->basePath}/app/Constants/DatabaseTableConstant.php")
        );
        $routes = File::get("{$this->basePath}/routes/api.php");
        $this->assertStringContainsString("Route::prefix('app-versions')", $routes);
        $this->assertStringContainsString("<?php\n\nuse App\\Http\\Controllers\\AppVersionController;\nuse Illuminate\\Support\\Facades\\Route;\n", $routes);
        $this->assertStringNotContainsString("'/all'", $routes);
        $this->assertValidPhp("{$this->basePath}/routes/api.php");

        // The routes land inside the authenticated group, never in the public one after it.
        $authenticatedGroupEnd = strpos($routes, "});\n\n// Public");
        $this->assertNotFalse($authenticatedGroupEnd);
        $this->assertLessThan($authenticatedGroupEnd, strpos($routes, "Route::prefix('app-versions')"));
    }

    #[Test]
    public function test_routes_are_never_added_outside_an_authenticated_group(): void
    {
        $this->writeRoutes("<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n// auth:api is not applied here\nRoute::middleware(['throttle:public'])->group(function () {\n});\n");

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])
            ->expectsOutputToContain('Could not locate a route group with the auth:api middleware')
            ->assertExitCode(1);

        $this->assertStringNotContainsString('app-versions', File::get("{$this->basePath}/routes/api.php"));
    }

    #[Test]
    public function test_a_host_missing_a_file_it_edits_gets_nothing_generated(): void
    {
        $this->writeRoutes();
        File::delete("{$this->basePath}/app/Enums/UserPermission.php");

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])
            ->expectsOutputToContain('app/Enums/UserPermission.php')
            ->assertExitCode(1);

        $this->assertDirectoryDoesNotExist("{$this->basePath}/app/Models");
    }

    #[Test]
    public function test_an_existing_import_in_a_crlf_routes_file_is_not_added_twice(): void
    {
        $this->writeRoutes("<?php\r\n\r\nuse App\\Http\\Controllers\\AppVersionController;\r\nuse Illuminate\\Support\\Facades\\Route;\r\n\r\nRoute::middleware('auth:api')->group(function () {\r\n});\r\n");

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        $this->assertSame(1, substr_count(File::get("{$this->basePath}/routes/api.php"), 'use App\\Http\\Controllers\\AppVersionController;'));
        $this->assertValidPhp("{$this->basePath}/routes/api.php");
    }

    #[Test]
    public function test_only_the_missing_permission_cases_are_added(): void
    {
        $this->writeRoutes();
        $this->writePermissions("    case CREATE_APP_VERSION = 'create_app_version';\n");

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        $permissions = File::get("{$this->basePath}/app/Enums/UserPermission.php");
        foreach (['CREATE', 'UPDATE', 'DELETE'] as $action) {
            $this->assertSame(1, substr_count($permissions, "case {$action}_APP_VERSION ="));
        }
        $this->assertValidPhp("{$this->basePath}/app/Enums/UserPermission.php");
    }

    #[Test]
    public function test_a_permission_enum_without_a_case_fails_with_instructions(): void
    {
        $this->writeRoutes();
        $this->writePermissions('');

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])
            ->expectsOutputToContain('Add the AppVersion permissions manually')
            ->assertExitCode(1);
    }

    #[Test]
    public function test_the_seeding_reminder_appears_only_when_permissions_were_added(): void
    {
        $this->writeRoutes();

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])
            ->expectsOutputToContain('PermissionsSeeder')
            ->assertExitCode(0);
        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])
            ->doesntExpectOutputToContain('PermissionsSeeder')
            ->assertExitCode(0);
    }

    #[Test]
    public function test_each_generated_write_checks_its_permission_before_writing(): void
    {
        $this->writeRoutes();

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        // Create and update are authorized by their Form Request, which Laravel runs before the
        // controller body (and before validation); delete has no body, so the controller checks it.
        foreach (['Create' => 'CREATE', 'Update' => 'UPDATE'] as $request => $action) {
            $this->assertStringContainsString(
                "return Gate::allows(UserPermission::{$action}_APP_VERSION);",
                File::get("{$this->basePath}/app/Http/Requests/{$request}AppVersionRequest.php")
            );
        }

        $controller = File::get("{$this->basePath}/app/Http/Controllers/AppVersionController.php");
        $gate = strpos($controller, 'Gate::authorize(UserPermission::DELETE_APP_VERSION);');
        $write = strpos($controller, '$this->appVersionService->delete(');
        $this->assertNotFalse($gate);
        $this->assertNotFalse($write);
        $this->assertLessThan($write, $gate, 'delete must check its permission before it writes.');
    }

    #[Test]
    public function test_writes_are_gated_by_new_permission_cases(): void
    {
        $this->writeRoutes();

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        $permissions = File::get("{$this->basePath}/app/Enums/UserPermission.php");
        $this->assertStringContainsString(
            "    case READ_ACTIVITY_LOG = 'read_activity_log';\n"
            ."    case CREATE_APP_VERSION = 'create_app_version';\n"
            ."    case UPDATE_APP_VERSION = 'update_app_version';\n"
            ."    case DELETE_APP_VERSION = 'delete_app_version';\n",
            $permissions
        );
        $this->assertValidPhp("{$this->basePath}/app/Enums/UserPermission.php");

        $generated = File::get("{$this->basePath}/app/Http/Requests/CreateAppVersionRequest.php")
            .File::get("{$this->basePath}/app/Http/Requests/UpdateAppVersionRequest.php")
            .File::get("{$this->basePath}/app/Http/Controllers/AppVersionController.php");
        foreach (['CREATE', 'UPDATE', 'DELETE'] as $action) {
            $this->assertStringContainsString("UserPermission::{$action}_APP_VERSION)", $generated);
        }
    }

    #[Test]
    public function test_generated_code_follows_the_starters_strict_types_conventions(): void
    {
        $this->writeRoutes();

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        // The starter declares strict types in every file, so the route id reaches the service as
        // the controller's typed int parameter: whereNumber() guarantees the cast is exact.
        $routes = File::get("{$this->basePath}/routes/api.php");
        $this->assertStringContainsString("->whereNumber('appVersionId')", $routes);
        $this->assertStringNotContainsString('numeric_regex', $routes);
        $this->assertStringContainsString(
            '$this->appVersionService->update($appVersionId, $request->toData())',
            File::get("{$this->basePath}/app/Http/Controllers/AppVersionController.php")
        );

        $generatedFiles = array_filter(
            File::allFiles($this->basePath),
            fn (SplFileInfo $file): bool => $file->getExtension() === 'php' && ! in_array($file->getFilename(), ['api.php', 'DatabaseTableConstant.php', 'UserPermission.php'], true)
        );
        $this->assertNotEmpty($generatedFiles);

        foreach ($generatedFiles as $file) {
            $this->assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n", File::get($file->getPathname()), $file->getFilename());
        }
    }

    #[Test]
    public function test_generated_code_passes_the_repositorys_own_format_check(): void
    {
        // Against copies of this repository's real host files, so a change to them that the
        // generator's edits no longer fit fails here rather than in a fork.
        foreach (['app/Constants/DatabaseTableConstant.php', 'app/Enums/UserPermission.php', 'routes/api.php'] as $hostFile) {
            File::ensureDirectoryExists(dirname("{$this->basePath}/{$hostFile}"));
            File::copy("{$this->repositoryPath}/{$hostFile}", "{$this->basePath}/{$hostFile}");
        }

        $this->artisan('app:generate-resource', ['model' => 'Widget'])->assertExitCode(0);

        $result = Process::path($this->repositoryPath)->run([
            'vendor/bin/pint', '--test', '--config', "{$this->repositoryPath}/pint.json", "{$this->basePath}/app", "{$this->basePath}/database", "{$this->basePath}/routes", "{$this->basePath}/tests",
        ]);

        $this->assertTrue($result->successful(), $result->output().$result->errorOutput());
    }

    #[Test]
    public function test_every_generated_file_is_valid_php(): void
    {
        $this->writeRoutes();

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        foreach (File::allFiles($this->basePath) as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertValidPhp($file->getPathname());
            }
        }
    }

    #[Test]
    public function test_a_second_run_duplicates_nothing(): void
    {
        $this->writeRoutes();

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);
        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        $this->assertCount(1, File::glob("{$this->basePath}/database/migrations/*_create_app_versions_table.php"));
        $this->assertSame(1, substr_count(File::get("{$this->basePath}/app/Constants/DatabaseTableConstant.php"), 'APP_VERSIONS'));
        $this->assertSame(1, substr_count(File::get("{$this->basePath}/routes/api.php"), "Route::prefix('app-versions')"));
        $this->assertSame(1, substr_count(File::get("{$this->basePath}/app/Enums/UserPermission.php"), 'CREATE_APP_VERSION'));
    }

    #[Test]
    public function test_a_run_after_a_failed_one_adds_the_steps_it_missed(): void
    {
        // routes/api.php has no authenticated group: the run fails after the model and migration are written.
        $this->writeRoutes("<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n");
        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(1);
        $this->assertFileExists("{$this->basePath}/app/Models/AppVersion.php");

        $this->writeRoutes();

        $this->artisan('app:generate-resource', ['model' => 'AppVersion'])->assertExitCode(0);

        $this->assertStringContainsString("Route::prefix('app-versions')", File::get("{$this->basePath}/routes/api.php"));
        $this->assertCount(1, File::glob("{$this->basePath}/database/migrations/*_create_app_versions_table.php"));
    }
}
