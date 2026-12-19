<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\DeviceTokenData;
use App\Enums\AppPlatform;
use App\Enums\DeviceOs;
use App\Enums\DeviceType;
use App\Models\DeviceToken;
use App\Models\User;
use App\Repositories\DeviceTokenRepository;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Device tokens belong to one user. Every read and write is scoped to the caller, and another
 * user's token must answer exactly like one that does not exist — so the tests act as plain
 * users, never as an admin that could mask a missing owner check.
 */
class DeviceTokenFeatureTest extends TestCase
{
    private string $resource = '/api/device-tokens';

    /**
     * A plain user, authenticated for the following requests.
     */
    private function signedInUser(): User
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function payload(): array
    {
        return [
            'token' => fake()->sha256(),
            'appPlatform' => fake()->randomElement(AppPlatform::cases())->value,
            'deviceType' => fake()->randomElement(DeviceType::cases())->value,
            'deviceOs' => fake()->randomElement(DeviceOs::cases())->value,
            'deviceOsVersion' => fake()->numerify('##.##.##'),
        ];
    }

    #[Test]
    public function test_create(): void
    {
        $user = $this->signedInUser();
        $payload = $this->payload();

        $response = $this->post($this->resource, $payload);

        $response->assertCreated()->assertJson(['data' => ['userId' => $user->id] + $payload]);
    }

    #[Test]
    public function test_get_paginated_lists_only_the_callers_tokens(): void
    {
        $user = $this->signedInUser();
        $ownTokens = DeviceToken::factory()->count(3)->create(['user_id' => $user->id]);
        $foreignToken = DeviceToken::factory()->create();

        $response = $this->get($this->resource);

        $response->assertOk()->assertJsonStructure(['data', 'links', 'meta']);
        $ids = collect($response->json('data'))->pluck('id');
        self::assertEqualsCanonicalizing($ownTokens->pluck('id')->all(), $ids->all());
        self::assertNotContains($foreignToken->id, $ids->all());
    }

    #[Test]
    public function a_negative_page_size_still_returns_a_bounded_page(): void
    {
        $user = $this->signedInUser();
        DeviceToken::factory()->count(12)->create(['user_id' => $user->id]);

        $response = $this->get("{$this->resource}?perPage=-2");

        $response->assertOk();
        self::assertCount(10, $response->json('data'));
        self::assertSame(10, $response->json('meta.per_page'));
    }

    #[Test]
    public function test_get_paginated_filters_by_device_os(): void
    {
        $user = $this->signedInUser();
        $ios = DeviceToken::factory()->create(['user_id' => $user->id, 'device_os' => DeviceOs::IOS->value]);
        DeviceToken::factory()->create(['user_id' => $user->id, 'device_os' => DeviceOs::ANDROID->value]);

        $response = $this->get("{$this->resource}?deviceOs=".DeviceOs::IOS->value);

        $response->assertOk();
        self::assertSame([$ios->id], collect($response->json('data'))->pluck('id')->all());
    }

    #[Test]
    public function test_get_by_id(): void
    {
        $user = $this->signedInUser();
        $deviceToken = DeviceToken::factory()->create(['user_id' => $user->id]);

        $this->get("{$this->resource}/{$deviceToken->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $deviceToken->id);
    }

    #[Test]
    public function test_update(): void
    {
        $user = $this->signedInUser();
        $deviceToken = DeviceToken::factory()->create(['user_id' => $user->id]);
        $payload = $this->payload();

        $this->put("{$this->resource}/{$deviceToken->id}", $payload)
            ->assertOk()
            ->assertJson(['data' => ['id' => $deviceToken->id, 'userId' => $user->id, 'token' => $payload['token']]]);
    }

    #[Test]
    public function test_delete(): void
    {
        $user = $this->signedInUser();
        $deviceToken = DeviceToken::factory()->create(['user_id' => $user->id]);

        $this->delete("{$this->resource}/{$deviceToken->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('device_tokens', ['id' => $deviceToken->id]);
    }

    #[Test]
    public function another_users_token_cannot_be_read_updated_or_deleted(): void
    {
        $this->signedInUser();
        /** @var DeviceToken $victimToken */
        $victimToken = DeviceToken::factory()->create();
        $before = $victimToken->only(['user_id', 'token', 'device_os', 'deleted_at']);
        $uri = "{$this->resource}/{$victimToken->id}";

        // Each answers exactly as for an id that does not exist, so ids cannot be probed.
        $this->get($uri)->assertNotFound()->assertExactJson(['message' => 'Record not found.']);
        $this->put($uri, $this->payload())->assertNotFound()->assertExactJson(['message' => 'Record not found.']);
        $this->delete($uri)->assertNotFound()->assertExactJson(['message' => 'Record not found.']);

        self::assertSame($before, $victimToken->refresh()->only(['user_id', 'token', 'device_os', 'deleted_at']));
    }

    #[Test]
    public function saving_an_existing_token_never_changes_its_owner(): void
    {
        // Defence in depth behind the owner-scoped lookup: even handed another user's id, an
        // update must not move a token to them.
        /** @var DeviceToken $deviceToken */
        $deviceToken = DeviceToken::factory()->create();
        $originalOwnerId = $deviceToken->user_id;
        /** @var User $otherUser */
        $otherUser = User::factory()->create();

        app(DeviceTokenRepository::class)->save(new DeviceTokenData(
            userId: $otherUser->id,
            token: fake()->sha256(),
            appPlatform: AppPlatform::MOBILE,
            deviceType: DeviceType::cases()[0],
            deviceOs: DeviceOs::ANDROID,
            deviceOsVersion: '1.0.0'
        ), $deviceToken);

        self::assertSame($originalOwnerId, $deviceToken->refresh()->user_id);
    }

    #[Test]
    public function a_missing_token_answers_like_another_users_token(): void
    {
        $this->signedInUser();
        $missingId = (int) DeviceToken::withTrashed()->max('id') + 1000;

        $this->get("{$this->resource}/{$missingId}")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Record not found.']);
    }

    #[Test]
    public function relations_cannot_be_loaded_on_device_tokens(): void
    {
        // A device token's owner is the caller; nothing about the owner is loaded through this resource.
        $user = $this->signedInUser();
        $deviceToken = DeviceToken::factory()->create(['user_id' => $user->id]);

        foreach ([$this->resource, "{$this->resource}/{$deviceToken->id}"] as $path) {
            $this->get("{$path}?relations=user")
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['relations' => 'The requested relation is not supported.']);
        }
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidDeviceTokenFields(): array
    {
        return [
            'unknown platform' => ['appPlatform', 'windows-phone'],
            'unknown device type' => ['deviceType', 'toaster'],
            'unknown OS' => ['deviceOs', 'beos'],
            'token not a string' => ['token', ['nested']],
            'token missing' => ['token', null],
        ];
    }

    #[Test]
    #[DataProvider('invalidDeviceTokenFields')]
    public function an_invalid_field_is_a_validation_error_and_creates_nothing(string $field, mixed $value): void
    {
        $this->signedInUser();
        $payload = $this->payload();
        $payload[$field] = $value;

        $this->postJson($this->resource, $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        self::assertSame(0, DeviceToken::withTrashed()->count());
    }
}
