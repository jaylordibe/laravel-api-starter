<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\ModelNameUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ModelNameUtilTest extends TestCase
{
    #[Test]
    public function test_resolve_keeps_a_studly_case_name(): void
    {
        $this->assertSame('AppVersion', ModelNameUtil::resolve('AppVersion'));
    }

    #[Test]
    public function test_resolve_normalises_lowercase_input_to_studly_case(): void
    {
        $this->assertSame('Appversion', ModelNameUtil::resolve('appversion'));
    }

    #[Test]
    public function test_resolve_trims_surrounding_whitespace(): void
    {
        $this->assertSame('AppVersion', ModelNameUtil::resolve('  AppVersion  '));
    }

    #[DataProvider('unusableModelNameProvider')]
    #[Test]
    public function test_resolve_rejects_names_that_cannot_be_a_class_or_path(string $modelName): void
    {
        $this->assertNull(ModelNameUtil::resolve($modelName));
    }

    /**
     * Names that must never reach app_path() or a class declaration.
     *
     * @return array<string, array<int, string>>
     */
    public static function unusableModelNameProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace only' => ['   '],
            'path traversal' => ['../../etc/passwd'],
            'directory separator' => ['Models/AppVersion'],
            'leading digit' => ['1AppVersion'],
            'hyphen' => ['App-Version'],
            'underscore' => ['App_Version'],
            'space' => ['App Version'],
            'dot' => ['AppVersion.php'],
            'backslash' => ['App\\Version'],
            'null byte' => ["AppVersion\0"],
        ];
    }

    #[Test]
    public function test_tokens_cover_every_casing_variant_for_a_compound_name(): void
    {
        $tokens = ModelNameUtil::tokens('AppVersion');

        $this->assertSame('AppVersion', $tokens['{{modelName}}']);
        $this->assertSame('AppVersions', $tokens['{{modelNamePlural}}']);
        $this->assertSame('appVersion', $tokens['{{modelNameCamelCase}}']);
        $this->assertSame('appVersions', $tokens['{{modelNameCamelCasePlural}}']);
        $this->assertSame('app-version', $tokens['{{modelNameKebabCase}}']);
        $this->assertSame('app-versions', $tokens['{{modelNameKebabCasePlural}}']);
        $this->assertSame('APP-VERSIONS', $tokens['{{modelNameUpperKebabCasePlural}}']);
        $this->assertSame('app_version', $tokens['{{modelNameSnakeCase}}']);
        $this->assertSame('app_versions', $tokens['{{modelNameSnakeCasePlural}}']);
        $this->assertSame('APP_VERSION', $tokens['{{modelNameUpperSnakeCase}}']);
        $this->assertSame('APP_VERSIONS', $tokens['{{modelNameUpperSnakeCasePlural}}']);
        $this->assertSame('app version', $tokens['{{modelNameSpaceCase}}']);
        $this->assertSame('app versions', $tokens['{{modelNameSpaceCasePlural}}']);
        $this->assertSame('App Version', $tokens['{{modelNameUpperWordSpaceCase}}']);
        $this->assertSame('App version', $tokens['{{modelNameUpperFirstSpaceCase}}']);
        $this->assertSame('appVersionId', $tokens['{{modelNameId}}']);
    }

    #[Test]
    public function test_token_keys_are_unique_so_no_substitution_is_shadowed(): void
    {
        $tokens = ModelNameUtil::tokens('AppVersion');

        $this->assertCount(16, $tokens);
        $this->assertSame(array_unique(array_keys($tokens)), array_keys($tokens));
    }

    #[Test]
    public function test_tokens_handle_an_irregular_plural(): void
    {
        $tokens = ModelNameUtil::tokens('Person');

        $this->assertSame('People', $tokens['{{modelNamePlural}}']);
        $this->assertSame('people', $tokens['{{modelNameSnakeCasePlural}}']);
    }

    #[Test]
    public function test_table_name_is_snake_case_plural(): void
    {
        $this->assertSame('app_versions', ModelNameUtil::tableName('AppVersion'));
    }

    #[Test]
    public function test_table_constant_name_is_upper_snake_case_plural(): void
    {
        $this->assertSame('APP_VERSIONS', ModelNameUtil::tableConstantName('AppVersion'));
    }

    #[Test]
    public function test_route_prefix_is_kebab_case_plural(): void
    {
        $this->assertSame('app-versions', ModelNameUtil::routePrefix('AppVersion'));
    }

    #[Test]
    public function test_permissions_gate_create_update_and_delete(): void
    {
        $this->assertSame([
            'CREATE_APP_VERSION' => 'create_app_version',
            'UPDATE_APP_VERSION' => 'update_app_version',
            'DELETE_APP_VERSION' => 'delete_app_version',
        ], ModelNameUtil::permissions('AppVersion'));
    }
}
