<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AppPlatform;
use App\Models\AppVersion;
use App\Models\User;
use App\Utils\AppUtil;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AppVersionFeatureTest extends TestCase
{
    private string $resource = '/api/app-versions';

    #[Test]
    public function test_create_app_version(): void
    {
        $this->actingAsSystemAdmin();
        $payload = [
            'version' => fake()->unique()->numerify('##.##.##'),
            'description' => fake()->text(),
            'platform' => fake()->randomElement(AppPlatform::cases())->value,
            'releaseDate' => now()->millisecond(0)->toISOString(),
            'downloadUrl' => fake()->url(),
            'forceUpdate' => fake()->boolean(),
        ];
        $response = $this->post($this->resource, $payload);

        $response->assertCreated()->assertJson(['data' => $payload]);
    }

    /**
     * The same version on the same platform is refused with a 422 on `version`, not a server error.
     */
    #[Test]
    public function a_duplicate_version_for_the_same_platform_is_refused(): void
    {
        $this->actingAsSystemAdmin();
        /** @var AppVersion $existing */
        $existing = AppVersion::factory()->create();
        $payload = [
            'version' => $existing->version,
            'description' => fake()->text(),
            'platform' => $existing->platform->value,
            'releaseDate' => now()->millisecond(0)->toISOString(),
            'downloadUrl' => fake()->url(),
            'forceUpdate' => false,
        ];

        $this->post($this->resource, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['version' => 'The version has already been taken.']);
    }

    /**
     * Publishing a release is an admin action: `latest` is public, so a planted version with a
     * future release date and forceUpdate would reach every client.
     */
    #[Test]
    public function a_user_without_permission_cannot_create_update_or_delete_app_versions(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);
        /** @var AppVersion $appVersion */
        $appVersion = AppVersion::factory()->create();
        $before = $appVersion->only(['version', 'force_update', 'download_url', 'deleted_at']);
        $attackerUrl = 'https://attacker.example/'.AppUtil::generateUniqueToken();
        $payload = [
            'version' => '99.99.99',
            'platform' => $appVersion->platform->value,
            // In the past, so even a regression that let it through could never become `latest`.
            'releaseDate' => now()->subYears(10)->millisecond(0)->toISOString(),
            'downloadUrl' => $attackerUrl,
            'forceUpdate' => true,
        ];

        $this->post($this->resource, $payload)->assertForbidden();
        $this->put("{$this->resource}/{$appVersion->id}", $payload)->assertForbidden();
        $this->delete("{$this->resource}/{$appVersion->id}")->assertForbidden();

        self::assertSame($before, $appVersion->refresh()->only(['version', 'force_update', 'download_url', 'deleted_at']));
        self::assertFalse(AppVersion::withTrashed()->where('download_url', $attackerUrl)->exists());
    }

    #[Test]
    public function test_get_paginated_app_versions(): void
    {
        $this->actingAsSystemAdmin();
        AppVersion::factory()->count(15)->create();
        $response = $this->get($this->resource);

        $response->assertOk()->assertJsonStructure(['data', 'links', 'meta']);

        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertNotEmpty($data);

        $links = $response->json('links');
        $this->assertIsArray($links);
        $this->assertNotEmpty($links);

        $meta = $response->json('meta');
        $this->assertIsArray($meta);
        $this->assertNotEmpty($meta);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsupportedRelations(): array
    {
        return [
            'audit relation' => ['createdByUser'],
            'aliased relation columns' => [urlencode('createdByUser:id,password as address')],
            'model method as a relation' => ['save'],
        ];
    }

    /**
     * An unsupported relation is a 422 keyed to `relations` — never a 500 — on the list and on a
     * single record, and nothing it names is loaded, changed or echoed back.
     */
    #[Test]
    #[DataProvider('unsupportedRelations')]
    public function an_unsupported_relation_is_rejected(string $relations): void
    {
        $this->actingAsSystemAdmin();
        /** @var AppVersion $appVersion */
        $appVersion = AppVersion::factory()->create();

        foreach ([$this->resource, "{$this->resource}/{$appVersion->id}"] as $path) {
            $this
                ->get("{$path}?relations={$relations}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['relations' => 'The requested relation is not supported.']);
        }

        self::assertNull($appVersion->refresh()->deleted_at);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function unsupportedListQueries(): array
    {
        return [
            'column selection' => ['columns='.urlencode('id|created_by as version'), 'columns', 'Column selection is not supported.'],
            'unknown sort field' => ['sortField=download_url', 'sortField', 'The requested sort field is not supported.'],
            'bad sort direction' => ['sortDirection=sideways', 'sortDirection', 'The sort direction must be asc or desc.'],
        ];
    }

    #[Test]
    #[DataProvider('unsupportedListQueries')]
    public function an_unsupported_list_query_is_rejected(string $query, string $field, string $message): void
    {
        $this->actingAsSystemAdmin();

        $this
            ->get("{$this->resource}?{$query}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);
    }

    /**
     * Three app versions with distinct creation and release times, oldest first.
     *
     * @return array<int>
     */
    private function createDatedAppVersions(): array
    {
        return collect([3, 2, 1])
            ->map(fn (int $daysAgo): int => AppVersion::factory()->create([
                'created_at' => now()->subDays($daysAgo),
                'release_date' => now()->subDays($daysAgo),
            ])->id)
            ->all();
    }

    /**
     * The given ids in the order a list request returns them.
     *
     * @param  array<int>  $ids
     * @return array<int>
     */
    private function listedOrderOf(string $query, array $ids): array
    {

        return collect($this->get("{$this->resource}?perPage=-1{$query}")->assertOk()->json('data'))
            ->pluck('id')
            ->intersect($ids)
            ->values()
            ->all();
    }

    #[Test]
    public function a_list_can_be_sorted_by_an_allowed_field_in_either_direction(): void
    {
        $this->actingAsSystemAdmin();
        $oldestFirst = $this->createDatedAppVersions();

        self::assertSame($oldestFirst, $this->listedOrderOf('&sortField=release_date&sortDirection=asc', $oldestFirst));
        self::assertSame(array_reverse($oldestFirst), $this->listedOrderOf('&sortField=release_date&sortDirection=DESC', $oldestFirst));
    }

    #[Test]
    public function a_list_is_newest_first_by_default(): void
    {
        $this->actingAsSystemAdmin();
        $oldestFirst = $this->createDatedAppVersions();

        self::assertSame(array_reverse($oldestFirst), $this->listedOrderOf('', $oldestFirst));
    }

    #[Test]
    public function a_write_ignores_list_query_values(): void
    {
        $this->actingAsSystemAdmin();
        /** @var AppVersion $appVersion */
        $appVersion = AppVersion::factory()->create();
        $payload = [
            'version' => $appVersion->version,
            'description' => 'Changed',
            'platform' => $appVersion->platform->value,
            'releaseDate' => now()->millisecond(0)->toISOString(),
            'forceUpdate' => false,
        ];

        $this->put("{$this->resource}/{$appVersion->id}?relations=createdByUser&sortField=x", $payload + ['columns' => 'id'])
            ->assertOk()
            ->assertJson(['data' => ['description' => 'Changed']])
            ->assertJsonMissingPath('data.createdByUser');
    }

    #[Test]
    public function test_get_app_version_by_id(): void
    {
        $this->actingAsSystemAdmin();
        $appVersion = AppVersion::factory()->create();
        $response = $this->get("{$this->resource}/{$appVersion->id}");

        $response->assertOk()->assertJsonPath('data.id', $appVersion->id);
    }

    #[Test]
    public function test_get_latest_app_version_by_platform(): void
    {
        /** @var AppVersion $appVersion */
        $appVersion = AppVersion::factory()->create([
            'release_date' => now()->addMonth(),
        ]);
        $response = $this->get("{$this->resource}/latest?platform={$appVersion->platform->value}");

        $response->assertOk()->assertJsonPath('data.id', $appVersion->id);
    }

    #[Test]
    public function test_update_app_version(): void
    {
        $this->actingAsSystemAdmin();
        $appVersion = AppVersion::factory()->create();
        $payload = [
            'version' => $appVersion->version,
            'description' => fake()->text(),
            // Its own version and platform: the uniqueness rule must ignore the record being updated.
            'platform' => $appVersion->platform->value,
            'releaseDate' => now()->millisecond(0)->toISOString(),
            'downloadUrl' => fake()->url(),
            'forceUpdate' => fake()->boolean(),
        ];
        $response = $this->put("{$this->resource}/{$appVersion->id}", $payload);

        // For assertion
        $payload['id'] = $appVersion->id;

        $response->assertOk()->assertJson(['data' => $payload]);
    }

    #[Test]
    public function test_delete_app_version(): void
    {
        $this->actingAsSystemAdmin();
        $appVersion = AppVersion::factory()->create();
        $response = $this->delete("{$this->resource}/{$appVersion->id}");

        $response->assertNoContent();
        self::assertSoftDeleted($appVersion);
        $this->delete("{$this->resource}/{$appVersion->id}")->assertNotFound()->assertExactJson(['message' => 'Record not found.']);
    }

    #[Test]
    public function pagination_reports_exact_totals_and_pages(): void
    {
        // Each test runs in its own rolled-back transaction, so these are the only app versions.
        $this->actingAsSystemAdmin();
        $oldestFirst = collect(range(25, 1))
            ->map(fn (int $daysAgo): int => AppVersion::factory()->create(['created_at' => now()->subDays($daysAgo)])->id)
            ->all();

        $response = $this->getJson("{$this->resource}?perPage=10&page=3")->assertOk();

        self::assertSame(25, $response->json('meta.total'));
        self::assertSame(10, $response->json('meta.per_page'));
        self::assertSame(3, $response->json('meta.current_page'));
        self::assertSame(3, $response->json('meta.last_page'));
        // Newest first, so the last page holds the five oldest.
        self::assertSame(array_reverse(array_slice($oldestFirst, 0, 5)), collect($response->json('data'))->pluck('id')->all());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidAppVersionFields(): array
    {
        return [
            'unknown platform' => ['platform', 'windows-phone'],
            'release date not a date' => ['releaseDate', 'soon'],
            'release date not UTC ISO' => ['releaseDate', '2026-01-01 10:00:00'],
            'force update not a boolean' => ['forceUpdate', 'sometimes'],
            'download URL not a URL' => ['downloadUrl', 'not a url'],
            'version missing' => ['version', null],
        ];
    }

    #[Test]
    #[DataProvider('invalidAppVersionFields')]
    public function an_invalid_field_is_a_validation_error_and_creates_nothing(string $field, mixed $value): void
    {
        $this->actingAsSystemAdmin();
        $payload = [
            'version' => '1.2.3',
            'platform' => fake()->randomElement(AppPlatform::cases())->value,
            'releaseDate' => now()->millisecond(0)->toISOString(),
            'forceUpdate' => false,
        ];
        $payload[$field] = $value;

        $this->postJson($this->resource, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        self::assertSame(0, AppVersion::withTrashed()->count());
    }

    #[Test]
    public function an_unparseable_release_date_filter_is_rejected(): void
    {
        $this->actingAsSystemAdmin();

        foreach (['releaseDateStart' => 'releaseDateStart=soon', 'releaseDateEnd' => 'releaseDateEnd[]=2024-01-01'] as $filter => $query) {
            $this->getJson("{$this->resource}?{$query}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors($filter);
        }
    }

    #[Test]
    public function the_latest_version_of_a_platform_without_one_is_not_found(): void
    {
        $this->getJson("{$this->resource}/latest?platform=".AppPlatform::cases()[0]->value)
            ->assertNotFound()
            ->assertExactJson(['message' => 'Record not found.']);
    }

    #[Test]
    public function the_latest_version_needs_a_platform(): void
    {
        $this->getJson("{$this->resource}/latest")->assertUnprocessable()->assertJsonValidationErrors('platform');
    }

    #[Test]
    public function a_caller_without_the_permission_is_refused_before_validation(): void
    {
        Passport::actingAs(User::factory()->create());

        // An empty payload would be a 422 listing every rule; the permission check must answer first.
        $this->postJson($this->resource, [])->assertForbidden()->assertJsonMissingPath('errors');

        /** @var AppVersion $appVersion */
        $appVersion = AppVersion::factory()->create();
        $this->putJson("{$this->resource}/{$appVersion->id}", [])->assertForbidden()->assertJsonMissingPath('errors');
    }

    #[Test]
    public function the_same_version_on_another_platform_is_allowed(): void
    {
        $this->actingAsSystemAdmin();
        /** @var AppVersion $existing */
        $existing = AppVersion::factory()->create(['platform' => AppPlatform::cases()[0]]);
        $payload = $this->appVersionPayload($existing->version, AppPlatform::cases()[1]);

        $this->postJson($this->resource, $payload)->assertCreated();
    }

    #[Test]
    public function a_deleted_version_can_be_published_again(): void
    {
        $this->actingAsSystemAdmin();
        /** @var AppVersion $existing */
        $existing = AppVersion::factory()->create();
        $existing->delete();

        $this->postJson($this->resource, $this->appVersionPayload($existing->version, $existing->platform))->assertCreated();
    }

    /**
     * @return array<string, mixed>
     */
    private function appVersionPayload(string $version, AppPlatform $platform): array
    {
        return [
            'version' => $version,
            'description' => fake()->text(),
            'platform' => $platform->value,
            'releaseDate' => now()->millisecond(0)->toISOString(),
            'downloadUrl' => fake()->url(),
            'forceUpdate' => false,
        ];
    }
}
