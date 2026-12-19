<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Utils\ModelNameUtil;
use App\Utils\PhpSourceUtil;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class GenerateResourceCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:generate-resource {model : The StudlyCase model name, e.g. AppVersion}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate resources for a model';

    /**
     * Layers generated on every run, as stub name => path relative to the app root.
     *
     * "{{modelName}}" is substituted before the path is resolved.
     *
     * @var array<string, string>
     */
    private const array RESOURCE_LAYERS = [
        'Factory' => 'database/factories/{{modelName}}Factory.php',
        'CreateRequest' => 'app/Http/Requests/Create{{modelName}}Request.php',
        'UpdateRequest' => 'app/Http/Requests/Update{{modelName}}Request.php',
        'FilterRequest' => 'app/Http/Requests/{{modelName}}FilterRequest.php',
        'Resource' => 'app/Http/Resources/{{modelName}}Resource.php',
        'Data' => 'app/Data/{{modelName}}Data.php',
        'FilterData' => 'app/Data/{{modelName}}FilterData.php',
        'UnitTest' => 'tests/Unit/{{modelName}}UnitTest.php',
        'FeatureTest' => 'tests/Feature/{{modelName}}FeatureTest.php',
        'Controller' => 'app/Http/Controllers/{{modelName}}Controller.php',
        'Service' => 'app/Services/{{modelName}}Service.php',
        'Repository' => 'app/Repositories/{{modelName}}Repository.php',
    ];

    /**
     * Host files the command edits, relative to the app root. All are checked before
     * anything is written, so a host missing one gets no half-generated resource.
     *
     * @var list<string>
     */
    private const array HOST_FILES = [
        'app/Constants/DatabaseTableConstant.php',
        'app/Enums/UserPermission.php',
        'routes/api.php',
    ];

    /**
     * Whether this run added permission cases, which then need seeding.
     */
    private bool $addedPermissions = false;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // The application can resolve the same command instance for more than one run.
        $this->addedPermissions = false;
        $modelName = ModelNameUtil::resolve((string) $this->argument('model'));

        if ($modelName === null) {
            $this->error('Model name must be alphanumeric and start with a letter, e.g. "AppVersion".');

            return self::FAILURE;
        }

        $missingHostFiles = array_filter(self::HOST_FILES, fn (string $file): bool => ! File::exists(base_path($file)));

        if ($missingHostFiles !== []) {
            $this->error('This command edits files a laravel-api-starter app provides, and these are missing: '.implode(', ', $missingHostFiles).'. Nothing was generated.');

            return self::FAILURE;
        }

        $this->info(PHP_EOL."Generating resources for {$modelName} model...".PHP_EOL);

        // Every step skips what already exists (a file, a create-table migration for the
        // table, the constant, the permission cases, the route group), so a re-run
        // completes whatever an earlier run left out and duplicates nothing.
        if (! ($this->createModelFile($modelName)
            && $this->createMigrationFile($modelName)
            && $this->addPermissions($modelName)
            && $this->addRoutes($modelName))) {
            return self::FAILURE;
        }

        foreach (self::RESOURCE_LAYERS as $stubName => $relativePath) {
            if (! $this->createFileFromStub($modelName, $stubName, $relativePath)) {
                return self::FAILURE;
            }
        }

        $this->info(PHP_EOL."Done generating resources for {$modelName} model".PHP_EOL);

        if ($this->addedPermissions) {
            $this->warn('Creating, updating and deleting are gated by the new UserPermission cases, and');
            $this->warn('answer 403 for everyone until they are seeded: run');
            $this->warn('`php artisan db:seed --class=PermissionsSeeder`. Grant them to other roles in');
            $this->warn('UserPermission::fromUserRole() if needed.'.PHP_EOL);
        }

        return self::SUCCESS;
    }

    /**
     * Create the model file.
     */
    private function createModelFile(string $modelName): bool
    {
        return $this->createFileFromStub($modelName, 'Model', "app/Models/{$modelName}.php");
    }

    /**
     * Create the migration file and register its table name constant.
     */
    private function createMigrationFile(string $modelName): bool
    {
        $tableName = ModelNameUtil::tableName($modelName);

        // The filename carries a timestamp, so an existing migration for this table
        // can never be matched by path. Match on the table instead, or a re-run would
        // add a second create-table migration and break `php artisan migrate`.
        if ($this->migrationExistsForTable($tableName)) {
            $this->line("A migration for the {$tableName} table already exists. Skipping...");

            return $this->addDatabaseTableConstant($modelName);
        }

        $migrationFileName = date('Y_m_d_His')."_create_{$tableName}_table.php";

        if (! $this->createFileFromStub($modelName, 'Migration', "database/migrations/{$migrationFileName}")) {
            return false;
        }

        return $this->addDatabaseTableConstant($modelName);
    }

    /**
     * Determine whether a create-table migration already exists for a table.
     */
    private function migrationExistsForTable(string $tableName): bool
    {
        return ! empty(File::glob(base_path("database/migrations/*_create_{$tableName}_table.php")));
    }

    /**
     * Register the table name on App\Constants\DatabaseTableConstant.
     */
    private function addDatabaseTableConstant(string $modelName): bool
    {
        $path = base_path('app/Constants/DatabaseTableConstant.php');
        $fileContents = $this->readFile($path);

        if ($fileContents === null) {
            return false;
        }

        $constantName = ModelNameUtil::tableConstantName($modelName);

        if (str_contains($fileContents, " {$constantName} =")) {
            $this->line("{$constantName} is already registered in {$path}. Skipping...");

            return true;
        }

        $constant = "    const string {$constantName} = '".ModelNameUtil::tableName($modelName)."';";
        $updatedFileContents = PhpSourceUtil::insertBeforeClosingBrace($fileContents, $constant);

        if ($updatedFileContents === null) {
            $this->error("Could not locate the closing brace of {$path}. Add {$constantName} manually.");

            return false;
        }

        return $this->writeFile($path, $updatedFileContents, 'updated');
    }

    /**
     * Add the permission cases that gate the resource's writes to UserPermission.
     */
    private function addPermissions(string $modelName): bool
    {
        $path = base_path('app/Enums/UserPermission.php');
        $fileContents = $this->readFile($path);

        if ($fileContents === null) {
            return false;
        }

        $missing = '';

        foreach (ModelNameUtil::permissions($modelName) as $caseName => $value) {
            if (preg_match('/^[ \\t]*case\\s+'.$caseName.'\\b/m', $fileContents) === 1) {
                $this->line("UserPermission::{$caseName} already exists. Skipping...");

                continue;
            }

            $missing .= "    case {$caseName} = '{$value}';\n";
        }

        if ($missing === '') {
            return true;
        }

        $updatedFileContents = PhpSourceUtil::insertAfterLastEnumCase($fileContents, $missing);

        if ($updatedFileContents === null) {
            $this->error("Could not locate a case in {$path}. Add the {$modelName} permissions manually.");

            return false;
        }

        $this->addedPermissions = $this->writeFile($path, $updatedFileContents, 'updated');

        return $this->addedPermissions;
    }

    /**
     * Register the resource routes on routes/api.php.
     */
    private function addRoutes(string $modelName): bool
    {
        $path = base_path('routes/api.php');
        $fileContents = $this->readFile($path);

        if ($fileContents === null) {
            return false;
        }

        $routePrefix = ModelNameUtil::routePrefix($modelName);

        if (str_contains($fileContents, "Route::prefix('{$routePrefix}')")) {
            $this->line("Routes for '{$routePrefix}' are already registered in {$path}. Skipping...");

            return true;
        }

        $controllerClass = "{$modelName}Controller";
        $useStatement = "use App\\Http\\Controllers\\{$controllerClass};\n";

        // Matched per line, so an existing import is found in a CRLF file too.
        if (preg_match('/^'.preg_quote(rtrim($useStatement), '/').'[ \t]*\R/m', $fileContents) !== 1) {
            $fileContents = PhpSourceUtil::insertUseStatementInOrder($fileContents, $useStatement);
        }

        $routes = $this->buildRoutes($modelName, $controllerClass, $routePrefix);
        $updatedFileContents = PhpSourceUtil::insertIntoRouteGroupGuardedBy($fileContents, $routes, 'auth:api');

        if ($updatedFileContents === null) {
            $this->error("Could not locate a route group with the auth:api middleware in {$path}. Add the {$routePrefix} routes to your authenticated group manually.");

            return false;
        }

        return $this->writeFile($path, $updatedFileContents, 'updated');
    }

    /**
     * Build the route block for a resource.
     */
    private function buildRoutes(string $modelName, string $controllerClass, string $routePrefix): string
    {
        $modelIdName = lcfirst($modelName).'Id';
        $controllerClassName = "{$controllerClass}::class";

        return <<<ROUTES

            // {$modelName} routes
            Route::prefix('{$routePrefix}')->group(function () {
                Route::post('/', [{$controllerClassName}, 'create']);
                Route::get('/', [{$controllerClassName}, 'getPaginated']);
                Route::get('/{{$modelIdName}}', [{$controllerClassName}, 'getById'])->whereNumber('{$modelIdName}');
                Route::put('/{{$modelIdName}}', [{$controllerClassName}, 'update'])->whereNumber('{$modelIdName}');
                Route::delete('/{{$modelIdName}}', [{$controllerClassName}, 'delete'])->whereNumber('{$modelIdName}');
            });

        ROUTES;
    }

    /**
     * Render a stub and write it to its destination.
     */
    private function createFileFromStub(string $modelName, string $stubName, string $relativePath): bool
    {
        $path = base_path(str_replace('{{modelName}}', $modelName, $relativePath));

        if (File::exists($path)) {
            $this->line("{$path} already exists. Skipping...");

            return true;
        }

        $stub = $this->readFile(base_path("stubs/resource/{$stubName}.stub"));

        if ($stub === null) {
            return false;
        }

        $tokens = ModelNameUtil::tokens($modelName);
        $contents = PhpSourceUtil::sortUseStatements(str_replace(array_keys($tokens), array_values($tokens), $stub));

        File::ensureDirectoryExists(dirname($path));

        return $this->writeFile($path, $contents, 'created');
    }

    /**
     * Read a file, reporting a usable error when it is missing or unreadable.
     */
    private function readFile(string $path): ?string
    {
        if (! File::exists($path)) {
            $this->error("{$path} was not found.");

            return null;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            $this->error("{$path} could not be read.");

            return null;
        }

        return $contents;
    }

    /**
     * Write a file, reporting success only when the write actually happened.
     */
    private function writeFile(string $path, string $contents, string $action): bool
    {
        if (file_put_contents($path, $contents) === false) {
            $this->error("{$path} could not be written.");

            return false;
        }

        $this->info("{$path} successfully {$action}".PHP_EOL);

        return true;
    }
}
