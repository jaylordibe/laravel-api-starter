<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ActivityLogType;
use App\Enums\AppPlatform;
use App\Enums\UserRole;
use App\Models\AppVersion;
use App\Models\User;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ActivityLogFeatureTest extends TestCase
{
    private string $resource = '/api/activity-logs';

    #[Test]
    public function test_create(): void
    {
        $this->actingAsSystemAdmin();
        $payload = [
            'logName' => fake()->randomElement(ActivityLogType::cases())->value,
            'description' => fake()->sentence,
            'properties' => [
                'platform' => fake()->randomElement(AppPlatform::cases())->value,
            ],
        ];
        $response = $this->post($this->resource, $payload);

        $expected = [
            'logName' => $payload['logName'],
            'description' => $payload['description'],
        ];
        $response->assertCreated()->assertJson(['data' => $expected]);
    }

    /**
     * Log $count activities caused by $user and return their ids.
     *
     *
     * @return array<int>
     */
    private function logActivitiesFor(User $user, int $count): array
    {
        return collect(range(1, $count))
            ->map(fn (int $index): int => activity()->causedBy($user)->log("Activity {$index}")->id)
            ->all();
    }

    /**
     * The ids returned by a list request.
     *
     *
     * @return array<int>
     */
    private function listedIds(string $query = ''): array
    {
        $response = $this->get("{$this->resource}?perPage=-1{$query}");
        $response->assertOk()->assertJsonStructure(['data', 'links', 'meta']);

        return collect($response->json('data'))->pluck('id')->all();
    }

    #[Test]
    public function test_get_paginated_lists_only_the_callers_activity(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var User $otherUser */
        $otherUser = User::factory()->create();
        $ownIds = $this->logActivitiesFor($user, 3);
        $otherIds = $this->logActivitiesFor($otherUser, 2);
        Passport::actingAs($user);

        // Omitted and 0 mean "my own" — never "everyone's".
        foreach (['', '&userId=0', "&userId={$user->id}"] as $query) {
            $ids = $this->listedIds($query);
            self::assertEqualsCanonicalizing($ownIds, $ids, "Query '{$query}' must list only the caller's activity.");
            self::assertEmpty(array_intersect($otherIds, $ids));
        }

        // A non-number is refused rather than silently read as "my own".
        $this->getJson("{$this->resource}?userId=abc")->assertUnprocessable()->assertJsonValidationErrors('userId');
    }

    #[Test]
    public function activity_created_through_the_api_appears_in_the_callers_own_list(): void
    {
        // The API records the causer by id; the list filters on the User causer type — both ends
        // must agree, or a user's own activity would silently vanish from their list.
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);

        $createdId = $this->post($this->resource, [
            'logName' => fake()->randomElement(ActivityLogType::cases())->value,
            'description' => fake()->sentence,
            'properties' => ['platform' => fake()->randomElement(AppPlatform::cases())->value],
        ])->assertCreated()->json('data.id');

        self::assertSame([$createdId], $this->listedIds());
    }

    #[Test]
    public function activity_caused_by_a_non_user_with_the_same_id_is_not_listed(): void
    {
        // causer_id alone is not an owner: another model type can carry the same number.
        /** @var User $user */
        $user = User::factory()->create();
        [$ownId] = $this->logActivitiesFor($user, 1);
        $foreign = activity()->log('Caused by something that is not a user');
        $foreign->causer_type = AppVersion::class;
        $foreign->causer_id = $user->id;
        $foreign->save();
        Passport::actingAs($user);

        self::assertSame([$ownId], $this->listedIds());
    }

    #[Test]
    public function a_user_without_permission_cannot_list_another_users_activity(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        /** @var User $otherUser */
        $otherUser = User::factory()->create();
        $this->logActivitiesFor($otherUser, 2);
        Passport::actingAs($user);

        $this->get("{$this->resource}?userId={$otherUser->id}")->assertForbidden();
    }

    #[Test]
    public function an_admin_can_list_another_users_activity(): void
    {
        /** @var User $admin */
        $admin = User::factory()->withRole(UserRole::SYSTEM_ADMIN)->create();
        /** @var User $otherUser */
        $otherUser = User::factory()->create();
        $otherIds = $this->logActivitiesFor($otherUser, 2);
        Passport::actingAs($admin);

        self::assertEqualsCanonicalizing($otherIds, $this->listedIds("&userId={$otherUser->id}"));
    }

    #[Test]
    public function the_causer_can_be_loaded_and_is_rendered_as_a_user(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $this->logActivitiesFor($user, 1);
        Passport::actingAs($user);

        $response = $this->get("{$this->resource}?relations=causer")->assertOk();

        $item = $response->json('data.0');
        self::assertSame($user->id, $item['user']['id']);
        self::assertSame($user->email, $item['user']['email']);
        self::assertArrayNotHasKey('causer', $item);
        self::assertArrayNotHasKey('password', $item['user']);
    }

    #[Test]
    public function only_the_causer_relation_can_be_loaded(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);

        foreach (['subject', 'causer.roles', 'causer:id,email'] as $relations) {
            $this->get("{$this->resource}?relations=".urlencode($relations))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['relations' => 'The requested relation is not supported.']);
        }
    }

    #[Test]
    public function an_unparseable_date_filter_is_a_bad_request(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);

        foreach (['startDate', 'endDate'] as $filter) {
            foreach (["{$filter}=not-a-date", "{$filter}[]=2024-01-01"] as $query) {
                $this->getJson("{$this->resource}?{$query}")
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors($filter);
            }
        }
    }

    #[Test]
    public function creating_while_activity_logging_is_disabled_is_service_unavailable(): void
    {
        config(['activitylog.enabled' => false]);
        $this->actingAsSystemAdmin();

        $this->postJson($this->resource, ['logName' => ActivityLogType::cases()[0]->value, 'description' => 'Something happened.', 'properties' => ['platform' => AppPlatform::WEB->value]])
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'Activity logging is disabled.');
    }

    #[Test]
    public function an_activity_never_exposes_its_attribute_changes(): void
    {
        // activitylog v5 stores model diffs in attribute_changes; they can carry attributes a model's own
        // Resource hides, so the activity Resource drops them.
        $this->actingAsSystemAdmin();

        $this->postJson($this->resource, ['logName' => ActivityLogType::cases()[0]->value, 'description' => 'Something happened.', 'properties' => ['platform' => AppPlatform::WEB->value]])
            ->assertCreated()
            ->assertJsonMissingPath('data.attributeChanges');
    }
}
