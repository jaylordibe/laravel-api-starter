<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Http\Requests\CreateUserRequest;
use App\Models\User;
use App\Notifications\VerifyEmailChangeNotification;
use App\Repositories\UserRepository;
use App\Utils\AppUtil;
use App\Utils\DateUtil;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserFeatureTest extends TestCase
{
    private string $resource = '/api/users';

    #[Test]
    public function test_sign_up_user(): void
    {
        // Prevent the actual notification from being sent
        Notification::fake();

        $payload = [
            'firstName' => fake()->firstName(),
            'lastName' => fake()->lastName(),
            'phoneNumber' => fake()->phoneNumber(),
            'email' => AppUtil::generateUniqueToken().fake()->unique()->safeEmail(),
            'password' => 'password',
            'passwordConfirmation' => 'password',
        ];
        $response = $this->post("{$this->resource}/sign-up", $payload);

        $response->assertCreated()->assertExactJson(['message' => 'Sign up successful. Please check your email for verification link.']);
    }

    #[Test]
    public function test_get_auth_user(): void
    {
        $admin = $this->actingAsSystemAdmin();
        $response = $this->get("{$this->resource}/auth");

        $expected = [
            'id' => $admin->id,
            'firstName' => $admin->first_name,
            'lastName' => $admin->last_name,
            'username' => $admin->username,
            'email' => $admin->email,
        ];
        $response->assertOk()->assertJson(['data' => $expected]);
    }

    #[Test]
    public function test_update_auth_user_name(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);
        $payload = ['username' => AppUtil::generateUniqueToken().fake()->unique()->userName()];
        $response = $this->put("{$this->resource}/auth/username", $payload);

        $expected = [
            'id' => $user->id,
            'firstName' => $user->first_name,
            'middleName' => $user->middle_name,
            'lastName' => $user->last_name,
            'username' => Str::lower($payload['username']),
            'email' => $user->email,
            'timezone' => $user->timezone,
            'phoneNumber' => $user->phone_number,
            'birthdate' => $user->birthdate->toISOString(),
        ];
        $response->assertOk()->assertJson(['data' => $expected]);
    }

    #[Test]
    public function test_update_auth_user_email(): void
    {
        // Requesting a change leaves the current address in place until the new one is confirmed.
        Notification::fake();
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);
        $payload = ['email' => AppUtil::generateUniqueToken().fake()->unique()->safeEmail(), 'currentPassword' => 'password'];
        $response = $this->put("{$this->resource}/auth/email", $payload);

        $expected = [
            'id' => $user->id,
            'username' => $user->username,
            'email' => $user->email,
            'pendingEmail' => Str::lower($payload['email']),
        ];
        $response->assertOk()->assertJson(['data' => $expected]);
        self::assertNotNull($response->json('data.pendingEmailExpiresAt'));
        self::assertArrayNotHasKey('pendingEmailToken', $response->json('data'));

        self::assertNotNull($user->refresh()->email_verified_at);
        Notification::assertSentOnDemand(VerifyEmailChangeNotification::class, function (VerifyEmailChangeNotification $notification, array $channels, object $notifiable) use ($payload): bool {
            return $notifiable->routes['mail'] === Str::lower($payload['email']);
        });
    }

    #[Test]
    public function keeping_the_same_email_keeps_it_verified(): void
    {
        Notification::fake();
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);

        $this->put("{$this->resource}/auth/email", ['email' => Str::upper($user->email), 'currentPassword' => 'password'])->assertOk();

        self::assertNotNull($user->refresh()->email_verified_at);
        Notification::assertNothingSent();
    }

    #[Test]
    public function test_update_auth_user_password(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $token = $this->login($user->email);
        $payload = [
            'currentPassword' => 'password',
            'password' => 'new-password',
            'passwordConfirmation' => 'new-password',
        ];
        $response = $this->withToken($token)->put("{$this->resource}/auth/password", $payload);

        $response->assertNoContent();
        self::assertTrue(Hash::check('new-password', $user->refresh()->password));

        // The session that changed it stays signed in; every other session is signed out.
        $this->forgetAuthenticatedUsers();
        $this->withToken($token)->get("{$this->resource}/auth")->assertOk();
    }

    #[Test]
    public function changing_your_password_signs_out_your_other_sessions(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $currentToken = $this->login($user->email);
        $this->forgetAuthenticatedUsers();
        $otherToken = $this->login($user->email);

        $this->forgetAuthenticatedUsers();
        $this->withToken($currentToken)->put("{$this->resource}/auth/password", [
            'currentPassword' => 'password',
            'password' => 'new-password',
            'passwordConfirmation' => 'new-password',
        ])->assertNoContent();

        $this->forgetAuthenticatedUsers();
        $this->withToken($otherToken)->get("{$this->resource}/auth")->assertUnauthorized();
        $this->forgetAuthenticatedUsers();
        $this->withToken($currentToken)->get("{$this->resource}/auth")->assertOk();
    }

    /**
     * Changing your own password needs the current one.
     *
     * @return array<string, array{array<string, string>}>
     */
    public static function missingOrWrongCurrentPassword(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['currentPassword' => '']],
            'wrong' => [['currentPassword' => 'not-the-password']],
        ];
    }

    #[Test]
    #[DataProvider('missingOrWrongCurrentPassword')]
    public function self_password_change_requires_the_current_password(array $currentPassword): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);
        $payload = $currentPassword + [
            'password' => 'new-password',
            'passwordConfirmation' => 'new-password',
        ];

        $this->put("{$this->resource}/auth/password", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('currentPassword');

        self::assertTrue(Hash::check('password', $user->refresh()->password), 'The password must be unchanged.');
        $this->get("{$this->resource}/auth")->assertOk();
    }

    /**
     * A factory admin, so the actor is explicit in the test rather than borrowed from the seed data.
     */
    private function createAdmin(): User
    {
        return User::factory()->withRole(UserRole::SYSTEM_ADMIN)->create();
    }

    #[Test]
    public function admin_changing_their_own_password_also_needs_the_current_password(): void
    {
        $admin = $this->createAdmin();
        Passport::actingAs($admin);
        $payload = [
            'password' => 'new-password',
            'passwordConfirmation' => 'new-password',
        ];

        $this->put("{$this->resource}/{$admin->id}/password", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currentPassword' => 'The current password is incorrect.']);

        self::assertTrue(Hash::check('password', $admin->refresh()->password), 'The password must be unchanged.');
    }

    #[Test]
    public function admin_changing_their_own_password_with_the_current_password_succeeds(): void
    {
        $admin = $this->createAdmin();
        $token = $this->login($admin->email);
        $payload = [
            'currentPassword' => 'password',
            'password' => 'new-password',
            'passwordConfirmation' => 'new-password',
        ];

        $this->forgetAuthenticatedUsers();
        $this->withToken($token)->put("{$this->resource}/{$admin->id}/password", $payload)->assertNoContent();

        self::assertTrue(Hash::check('new-password', $admin->refresh()->password));
        $this->forgetAuthenticatedUsers();
        $this->withToken($token)->get("{$this->resource}/auth")->assertOk();
    }

    #[Test]
    public function test_create_user(): void
    {
        $this->actingAsSystemAdmin();
        $payload = [
            'firstName' => fake()->firstName(),
            'lastName' => fake()->lastName(),
            'phoneNumber' => fake()->phoneNumber(),
            'email' => AppUtil::generateUniqueToken().fake()->unique()->safeEmail(),
            'password' => 'password',
            'passwordConfirmation' => 'password',
            'role' => fake()->randomElement(UserRole::cases())->value,
        ];
        $response = $this->post("{$this->resource}", $payload);

        $expected = [
            'firstName' => $payload['firstName'],
            'lastName' => $payload['lastName'],
            'phoneNumber' => $payload['phoneNumber'],
            'email' => Str::lower($payload['email']),
            'username' => Str::lower(Str::replace('.', '', Str::before($payload['email'], '@'))),
        ];

        $response->assertCreated()->assertJson(['data' => $expected]);
    }

    #[Test]
    public function test_create_user_with_duplicate_email_is_a_validation_error(): void
    {
        $this->actingAsSystemAdmin();
        /** @var User $existingUser */
        $existingUser = User::factory()->create();
        $payload = [
            'firstName' => fake()->firstName(),
            'lastName' => fake()->lastName(),
            'phoneNumber' => fake()->phoneNumber(),
            'email' => $existingUser->email,
            'password' => 'password',
            'passwordConfirmation' => 'password',
            'role' => fake()->randomElement(UserRole::cases())->value,
        ];
        $response = $this->post("{$this->resource}", $payload);

        // Caught by the request's unique rule, as a field error — never the raw database error.
        $response->assertUnprocessable()->assertJsonValidationErrors(['email' => 'The email has already been taken.']);
        self::assertSame(1, User::query()->where('email', $existingUser->email)->count());
    }

    #[Test]
    public function test_get_paginated_users(): void
    {
        $this->actingAsSystemAdmin();
        $response = $this->get("{$this->resource}");

        $expected = [
            'data',
            'links',
            'meta',
        ];
        $response->assertOk()->assertJsonStructure($expected);
    }

    #[Test]
    public function test_get_user_by_id(): void
    {
        $this->actingAsSystemAdmin();
        /** @var User $user */
        $user = User::factory()->create();
        $response = $this->get("{$this->resource}/{$user->id}");

        $expected = [
            'id' => $user->id,
            'firstName' => $user->first_name,
            'middleName' => $user->middle_name,
            'lastName' => $user->last_name,
            'username' => $user->username,
            'email' => $user->email,
            'timezone' => $user->timezone,
            'phoneNumber' => $user->phone_number,
            'birthdate' => $user->birthdate->toISOString(),
        ];
        $response->assertOk()->assertJson(['data' => $expected]);
    }

    #[Test]
    public function test_update_user(): void
    {
        $this->actingAsSystemAdmin();
        /** @var User $user */
        $user = User::factory()->create();
        $payload = [
            'firstName' => fake()->firstName(),
            'middleName' => fake()->lastName(),
            'lastName' => fake()->lastName(),
            'timezone' => fake()->timezone(),
            'phoneNumber' => fake()->phoneNumber(),
            'birthdate' => now()->subYears(25)->startOfDay()->toISOString(),
        ];
        $response = $this->put("{$this->resource}/{$user->id}", $payload);

        $expected = [
            'id' => $user->id,
            'firstName' => $payload['firstName'],
            'middleName' => $payload['middleName'],
            'lastName' => $payload['lastName'],
            'timezone' => $payload['timezone'],
            'phoneNumber' => $payload['phoneNumber'],
            'birthdate' => DateUtil::stripMilliseconds($payload['birthdate']),
        ];

        $response->assertOk()->assertJson(['data' => $expected]);
    }

    #[Test]
    public function test_delete_user(): void
    {
        $this->actingAsSystemAdmin();
        /** @var User $user */
        $user = User::factory()->create();
        $response = $this->delete("{$this->resource}/{$user->id}");

        $response->assertNoContent();
        $this->assertSoftDeleted($user);
    }

    #[Test]
    public function test_update_user_password(): void
    {
        // An admin resetting SOMEONE ELSE's password needs no current password — the one path that
        // skips it — and the reset still signs the target out everywhere.
        /** @var User $user */
        $user = User::factory()->create();
        $userToken = $this->login($user->email);
        $this->forgetAuthenticatedUsers();
        $token = $this->login($this->createAdmin()->email);
        $payload = [
            'password' => 'reset-password',
            'passwordConfirmation' => 'reset-password',
        ];
        $this->forgetAuthenticatedUsers();
        $response = $this->withToken($token)->put("{$this->resource}/{$user->id}/password", $payload);

        $response->assertNoContent();
        self::assertTrue(Hash::check('reset-password', $user->refresh()->password));

        $this->forgetAuthenticatedUsers();
        $this->withToken($userToken)->get("{$this->resource}/auth")->assertUnauthorized();
    }

    #[Test]
    public function the_auth_user_still_includes_access_control_when_asked_for(): void
    {
        $this->actingAsSystemAdmin();

        $withAccess = $this->get("{$this->resource}/auth?includeAccessControl=true")->assertOk();
        self::assertContains(UserRole::SYSTEM_ADMIN->value, $withAccess->json('data.roles'));
        self::assertNotEmpty($withAccess->json('data.permissions'));

        $withoutAccess = $this->get("{$this->resource}/auth")->assertOk();
        self::assertArrayNotHasKey('roles', $withoutAccess->json('data'));
        self::assertArrayNotHasKey('permissions', $withoutAccess->json('data'));
    }

    #[Test]
    public function users_can_be_sorted_by_name_but_never_by_a_hidden_column(): void
    {
        $this->actingAsSystemAdmin();
        // Scoped by a unique marker so the seeded users never enter the list.
        $marker = Str::lower(AppUtil::generateUniqueToken());
        $expected = ["{$marker}a", "{$marker}b", "{$marker}c"];
        User::factory()->create(['last_name' => $expected[1]]);
        User::factory()->create(['last_name' => $expected[2]]);
        User::factory()->create(['last_name' => $expected[0]]);

        foreach (['asc' => $expected, 'desc' => array_reverse($expected)] as $direction => $expectedOrder) {
            $lastNames = collect($this
                ->get("{$this->resource}?search={$marker}&sortField=last_name&sortDirection={$direction}")
                ->assertOk()
                ->json('data'))
                ->pluck('lastName')
                ->all();

            self::assertSame($expectedOrder, $lastNames);
        }

        foreach (['password', 'remember_token'] as $hiddenColumn) {
            $this->get("{$this->resource}?sortField={$hiddenColumn}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['sortField' => 'The requested sort field is not supported.']);
        }
    }

    #[Test]
    public function a_user_record_never_carries_relations_or_selected_columns(): void
    {
        $this->actingAsSystemAdmin();
        /** @var User $user */
        $user = User::factory()->create();

        foreach (["{$this->resource}/{$user->id}?relations=roles", "{$this->resource}/{$user->id}?relations=tokens"] as $path) {
            $this->get($path)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['relations' => 'The requested relation is not supported.']);
        }

        $response = $this->get("{$this->resource}?columns=".urlencode('id|password as email'));
        $response->assertUnprocessable()->assertJsonValidationErrors(['columns' => 'Column selection is not supported.']);
        self::assertStringNotContainsString('$2y$', $response->getContent());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidBirthdates(): array
    {
        return [
            'not a date' => ['not-a-date'],
            'impossible date' => ['2024-02-30'],
            'number' => [12345],
            'relative offset into the far future' => ['1990-01-01 +5000000 years'],
            'relative offset before year zero' => ['2024-01-01 -3000 years'],
            'in the future' => ['2999-01-01'],
        ];
    }

    #[Test]
    #[DataProvider('invalidBirthdates')]
    public function an_invalid_birthdate_is_a_validation_error_not_a_server_error(mixed $birthdate): void
    {
        $this->actingAsSystemAdmin();
        /** @var User $user */
        $user = User::factory()->create();

        $before = $user->refresh()->getRawOriginal();

        $this->put("{$this->resource}/{$user->id}", [
            'firstName' => fake()->firstName(),
            'lastName' => fake()->lastName(),
            'phoneNumber' => fake()->phoneNumber(),
            'birthdate' => $birthdate,
        ])->assertUnprocessable()->assertJsonValidationErrors('birthdate');

        self::assertSame($before, $user->refresh()->getRawOriginal());
    }

    #[Test]
    public function sign_up_is_rate_limited_per_client(): void
    {
        Notification::fake();
        $this->withMiddleware(ThrottleRequests::class);
        $limit = (int) config('custom.rate_limits.sensitive');

        foreach (range(1, $limit + 1) as $attempt) {
            $response = $this->postJson("{$this->resource}/sign-up", [
                'firstName' => fake()->firstName(),
                'lastName' => fake()->lastName(),
                'phoneNumber' => fake()->phoneNumber(),
                'email' => "throttle{$attempt}@example.com",
                'password' => 'password',
                'passwordConfirmation' => 'password',
            ]);

            $response->assertStatus($attempt <= $limit ? 201 : 429);
        }
    }

    #[Test]
    public function signing_up_with_a_registered_email_is_a_validation_error(): void
    {
        Notification::fake();
        /** @var User $existingUser */
        $existingUser = User::factory()->create();

        // Any letter case: emails are stored lower-cased.
        foreach ([$existingUser->email, Str::upper($existingUser->email)] as $email) {
            $this->postJson("{$this->resource}/sign-up", [
                'firstName' => fake()->firstName(),
                'lastName' => fake()->lastName(),
                'phoneNumber' => fake()->phoneNumber(),
                'email' => $email,
                'password' => 'password',
                'passwordConfirmation' => 'password',
            ])->assertUnprocessable()->assertJsonValidationErrors(['email' => 'The email has already been taken.']);
        }

        self::assertSame(1, User::withTrashed()->where('email', $existingUser->email)->count());
        Notification::assertNothingSent();
    }

    #[Test]
    public function a_username_held_by_a_deleted_user_is_not_reused(): void
    {
        Notification::fake();
        User::factory()->create(['username' => 'jay', 'email' => 'jay@old.test'])->delete();

        $this->postJson("{$this->resource}/sign-up", [
            'firstName' => fake()->firstName(),
            'lastName' => fake()->lastName(),
            'phoneNumber' => fake()->phoneNumber(),
            'email' => 'jay@new.test',
            'password' => 'password',
            'passwordConfirmation' => 'password',
        ])->assertCreated();

        self::assertNotSame('jay', User::query()->where('email', 'jay@new.test')->value('username'));
    }

    #[Test]
    public function changing_another_users_password_without_the_permission_is_refused_before_validation(): void
    {
        /** @var User $other */
        $other = User::factory()->create();
        Passport::actingAs(User::factory()->create());

        $this->putJson("{$this->resource}/{$other->id}/password", [])
            ->assertForbidden()
            ->assertJsonMissingPath('errors');
    }

    #[Test]
    public function your_own_id_on_the_admin_password_route_needs_no_permission(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);

        // Reaches validation (422), so it was authorized as a self change.
        $this->putJson("{$this->resource}/{$user->id}/password", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password', 'passwordConfirmation']);
    }

    #[Test]
    public function the_update_user_permission_alone_allows_resetting_another_users_password(): void
    {
        // Authorization follows the permission, not a fixed list of roles: a fork's new role that is granted
        // UPDATE_USER can reset passwords.
        $role = Role::create(['name' => 'support', 'guard_name' => 'api']);
        $role->givePermissionTo(UserPermission::UPDATE_USER->value);
        /** @var User $support */
        $support = User::factory()->create();
        $support->assignRole($role);
        /** @var User $other */
        $other = User::factory()->create();
        Passport::actingAs($support);

        $this->putJson("{$this->resource}/{$other->id}/password", ['password' => 'reset-password', 'passwordConfirmation' => 'reset-password'])
            ->assertNoContent();
        self::assertTrue(Hash::check('reset-password', $other->refresh()->password));
    }

    #[Test]
    public function a_caller_without_the_permission_is_refused_before_validation_on_admin_user_routes(): void
    {
        /** @var User $other */
        $other = User::factory()->create();
        Passport::actingAs(User::factory()->create());

        $this->postJson($this->resource, [])->assertForbidden()->assertJsonMissingPath('errors');
        $this->putJson("{$this->resource}/{$other->id}", [])->assertForbidden()->assertJsonMissingPath('errors');
        $this->getJson("{$this->resource}?sortField=password")->assertForbidden()->assertJsonMissingPath('errors');
    }

    #[Test]
    public function a_missing_user_is_not_found_on_every_admin_route(): void
    {
        $this->actingAsSystemAdmin();
        $missingId = (int) User::withTrashed()->max('id') + 1000;
        $notFound = ['message' => 'Record not found.'];

        $this->getJson("{$this->resource}/{$missingId}")->assertNotFound()->assertExactJson($notFound);
        $this->putJson("{$this->resource}/{$missingId}", ['firstName' => 'Ann', 'lastName' => 'Lee', 'phoneNumber' => '+15555550100', 'birthdate' => now()->subYears(25)->startOfDay()->toISOString()])->assertNotFound()->assertExactJson($notFound);
        $this->deleteJson("{$this->resource}/{$missingId}")->assertNotFound()->assertExactJson($notFound);
        $this->putJson("{$this->resource}/{$missingId}/password", ['password' => 'reset-password', 'passwordConfirmation' => 'reset-password'])
            ->assertNotFound()
            ->assertExactJson($notFound);
    }

    #[Test]
    public function losing_an_admin_create_email_race_is_a_validation_error(): void
    {
        Notification::fake();
        $this->actingAsSystemAdmin();
        /** @var User $existing */
        $existing = User::factory()->create();
        $request = new class extends CreateUserRequest
        {
            public function rules(): array
            {
                return ['email' => ['required', 'string']] + array_diff_key(parent::rules(), ['email' => true]);
            }
        };
        $this->app->bind(CreateUserRequest::class, fn () => $request);
        // The only isEmailExists() call in create() is in the race handler, so this proves that path ran.
        $this->partialMock(UserRepository::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isEmailExists')->once()->passthru();
        });
        $usersBefore = User::withTrashed()->count();

        $this->postJson($this->resource, $this->createUserPayload($existing->email))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'The email has already been taken.']);

        self::assertSame($usersBefore, User::withTrashed()->count());
        Notification::assertNothingSent();
    }

    #[Test]
    public function losing_an_admin_create_username_race_is_a_conflict(): void
    {
        Notification::fake();
        $this->actingAsSystemAdmin();
        $this->partialMock(UserRepository::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isUsernameExists')->andReturnFalse();
        });
        User::factory()->create(['username' => 'racer']);

        $this->postJson($this->resource, $this->createUserPayload('racer@example.com'))
            ->assertConflict()
            ->assertJsonPath('message', 'Failed to create user. Please try again.');

        Notification::assertNothingSent();
    }

    /**
     * @return array<string, string>
     */
    private function createUserPayload(string $email): array
    {
        return [
            'firstName' => fake()->firstName(),
            'lastName' => fake()->lastName(),
            'phoneNumber' => fake()->phoneNumber(),
            'email' => $email,
            'password' => 'password',
            'passwordConfirmation' => 'password',
            'role' => UserRole::APP_ADMIN->value,
        ];
    }
}
