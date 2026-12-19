<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\UserConstant;
use App\Enums\Gender;
use App\Enums\UserRole;
use App\Http\Requests\UpdateUsernameRequest;
use App\Models\User;
use App\Repositories\UserRepository;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Validation of the self-service username and profile endpoints: every persisted field has a rule, input
 * is normalised before it is checked, and nothing outside the profile can be changed through it.
 */
class UserProfileValidationFeatureTest extends TestCase
{
    /**
     * A complete, valid profile payload.
     *
     * @return array<string, mixed>
     */
    private function validProfile(): array
    {
        return [
            'firstName' => 'Ada',
            'middleName' => 'King',
            'lastName' => 'Lovelace',
            'phoneNumber' => '+639171234567',
            'gender' => Gender::FEMALE->value,
            'birthdate' => now()->subYears(30)->startOfDay()->toISOString(),
            'timezone' => 'Asia/Manila',
            'address' => '12 St James Square, London',
        ];
    }

    #[Test]
    public function a_username_is_trimmed_and_lower_cased(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);
        $username = 'New.User_'.Str::random(6);

        $this->putJson('/api/users/auth/username', ['username' => "  {$username}  "])
            ->assertOk()
            ->assertJson(['data' => ['username' => Str::lower($username)]]);
    }

    #[Test]
    public function resubmitting_your_own_username_succeeds(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['username' => 'self'.Str::lower(Str::random(8))]);
        Passport::actingAs($user);

        $this->putJson('/api/users/auth/username', ['username' => Str::upper($user->username)])
            ->assertOk()
            ->assertJson(['data' => ['username' => $user->username]]);
    }

    public static function invalidUsernames(): array
    {
        return [
            'missing' => [null],
            'blank' => ['   '],
            'too short' => ['ab'],
            'too long' => [str_repeat('a', UserConstant::MAX_USERNAME_LENGTH + 1)],
            'contains @ (would be read as an email at sign-in)' => ['someone@example.com'],
            'contains a space' => ['two words'],
            'contains other punctuation' => ['name!'],
            'not a string' => [['name']],
        ];
    }

    #[Test]
    #[DataProvider('invalidUsernames')]
    public function an_invalid_username_is_a_validation_error(mixed $username): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);

        $this->putJson('/api/users/auth/username', ['username' => $username])
            ->assertUnprocessable();

        self::assertSame($user->username, $user->refresh()->username);
    }

    #[Test]
    public function a_username_another_account_holds_is_rejected(): void
    {
        /** @var User $taken */
        $taken = User::factory()->create(['username' => 'taken'.Str::lower(Str::random(8))]);
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);

        $this->putJson('/api/users/auth/username', ['username' => Str::upper($taken->username)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['username' => 'The username has already been taken.']);
    }

    #[Test]
    public function losing_a_username_race_is_a_client_error_not_a_server_error(): void
    {
        // Validation and the repository check both pass; the unique index catches the race.
        /** @var User $taken */
        $taken = User::factory()->create(['username' => 'race'.Str::lower(Str::random(8))]);
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);
        $this->partialMock(UserRepository::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isUsernameExists')->once()->andReturnFalse();
        });
        $request = new class extends UpdateUsernameRequest
        {
            public function rules(): array
            {
                return ['username' => ['required', 'string']];
            }
        };
        $this->app->bind(UpdateUsernameRequest::class, fn () => $request);

        $this->putJson('/api/users/auth/username', ['username' => $taken->username])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['username' => 'The username has already been taken.']);

        self::assertNotSame($taken->username, $user->refresh()->username);
    }

    #[Test]
    public function every_profile_field_is_persisted(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);
        $payload = $this->validProfile();

        $this->putJson('/api/users/auth', $payload)->assertOk()->assertJson(['data' => [
            'firstName' => 'Ada',
            'middleName' => 'King',
            'lastName' => 'Lovelace',
            'gender' => Gender::FEMALE->value,
            'timezone' => 'Asia/Manila',
            'address' => '12 St James Square, London',
        ]]);
    }

    #[Test]
    public function blank_optional_fields_are_stored_as_null(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['address' => 'Somewhere']);
        Passport::actingAs($user);
        $payload = ['middleName' => '  ', 'gender' => '', 'timezone' => '', 'address' => ''] + $this->validProfile();

        $this->putJson('/api/users/auth', $payload)->assertOk();

        $user->refresh();
        self::assertNull($user->middle_name);
        self::assertNull($user->gender);
        self::assertNull($user->timezone);
        self::assertNull($user->address);
    }

    public static function invalidProfiles(): array
    {
        return [
            'blank first name' => [['firstName' => '   ']],
            'blank last name' => [['lastName' => '']],
            'blank phone number' => [['phoneNumber' => ' ']],
            'first name too long' => [['firstName' => str_repeat('a', 256)]],
            'middle name too long' => [['middleName' => str_repeat('a', 256)]],
            'last name too long' => [['lastName' => str_repeat('a', 256)]],
            'phone number too long' => [['phoneNumber' => str_repeat('1', 256)]],
            'unknown gender' => [['gender' => 'unknown']],
            'gender not a string' => [['gender' => ['female']]],
            'unknown timezone' => [['timezone' => 'Mars/Olympus_Mons']],
            'timezone not a string' => [['timezone' => 8]],
            'address too long' => [['address' => str_repeat('a', 1001)]],
            'address not a string' => [['address' => ['line' => 'x']]],
        ];
    }

    #[Test]
    #[DataProvider('invalidProfiles')]
    public function an_invalid_profile_field_is_a_validation_error(array $override): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        Passport::actingAs($user);
        $before = $user->refresh()->getAttributes();

        $this->putJson('/api/users/auth', $override + $this->validProfile())
            ->assertUnprocessable();

        self::assertSame($before, $user->refresh()->getAttributes());
    }

    #[Test]
    public function the_profile_endpoint_cannot_change_identity_verification_ownership_or_access(): void
    {
        /** @var User $user */
        $user = User::factory()->unverified()->create();
        /** @var User $other */
        $other = User::factory()->create();
        Passport::actingAs($user);
        $before = $user->refresh();
        $otherBefore = $other->refresh()->getAttributes();

        $this->putJson('/api/users/auth', [
            'id' => $other->id,
            'username' => 'hijacked'.Str::lower(Str::random(6)),
            'email' => 'hijacked@example.com',
            'emailVerifiedAt' => now()->toISOString(),
            'email_verified_at' => now()->toISOString(),
            'password' => 'new-password',
            'pendingEmail' => 'hijacked@example.com',
            'profileImage' => 'https://evil.example/avatar.png',
            'roles' => [UserRole::SYSTEM_ADMIN->value],
            'createdBy' => $other->id,
        ] + $this->validProfile())->assertOk()->assertJsonPath('data.id', $user->id);

        $user->refresh();
        self::assertSame($before->username, $user->username);
        self::assertSame($before->email, $user->email);
        self::assertNull($user->email_verified_at);
        self::assertNull($user->pending_email);
        self::assertNull($user->profile_image);
        self::assertTrue(Hash::check('password', $user->password));
        self::assertFalse($user->hasRole(UserRole::SYSTEM_ADMIN->value));
        self::assertSame($before->created_by, $user->created_by);
        self::assertSame($otherBefore, $other->refresh()->getAttributes());
    }
}
