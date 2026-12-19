<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PasswordResetFeatureTest extends TestCase
{
    #[Test]
    public function a_reset_link_is_sent_and_opens_the_client_app(): void
    {
        Notification::fake();
        /** @var User $user */
        $user = User::factory()->create();

        $this->postJson('/api/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertExactJson(['message' => 'If that email has an account, a reset link has been sent.']);

        Notification::assertSentTo($user, ResetPasswordNotification::class, function (ResetPasswordNotification $notification) use ($user): bool {
            $url = $notification->toMail($user)->actionUrl;

            return str_starts_with($url, config('custom.app_frontend_url').'/reset-password?')
                && str_contains($url, 'token='.$notification->token)
                && str_contains($url, 'email='.urlencode($user->email));
        });
    }

    #[Test]
    public function an_unknown_email_gets_the_same_answer_and_nothing_is_sent(): void
    {
        Notification::fake();

        $this->postJson('/api/forgot-password', ['email' => 'nobody@example.test'])
            ->assertOk()
            ->assertExactJson(['message' => 'If that email has an account, a reset link has been sent.']);

        Notification::assertNothingSent();
    }

    #[Test]
    public function the_reset_email_is_queued(): void
    {
        self::assertInstanceOf(ShouldQueue::class, new ResetPasswordNotification('token'));
    }

    #[Test]
    public function a_valid_token_resets_the_password_and_signs_out_every_session(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $sessionToken = $this->login($user->email);
        $resetToken = Password::createToken($user);

        $this->forgetAuthenticatedUsers();
        $this->postJson('/api/reset-password', [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'brand-new-password',
            'passwordConfirmation' => 'brand-new-password',
        ])->assertOk()->assertExactJson(['message' => 'Password reset successfully.']);

        self::assertTrue(Hash::check('brand-new-password', $user->refresh()->password));
        $this->forgetAuthenticatedUsers();
        $this->withToken($sessionToken)->getJson('/api/users/auth')->assertUnauthorized();
        $this->forgetAuthenticatedUsers();
        $this->login($user->email, 'brand-new-password');
    }

    #[Test]
    public function a_token_cannot_be_used_twice_or_guessed(): void
    {
        /** @var User $user */
        $user = User::factory()->create();
        $resetToken = Password::createToken($user);
        $payload = ['email' => $user->email, 'password' => 'brand-new-password', 'passwordConfirmation' => 'brand-new-password'];

        $this->postJson('/api/reset-password', ['token' => 'not-the-token'] + $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => __(Password::INVALID_TOKEN)]);
        self::assertTrue(Hash::check('password', $user->refresh()->password));

        $this->postJson('/api/reset-password', ['token' => $resetToken] + $payload)->assertOk();
        $this->postJson('/api/reset-password', ['token' => $resetToken] + $payload)->assertUnprocessable();
    }

    #[Test]
    public function a_reset_needs_a_matching_confirmation(): void
    {
        /** @var User $user */
        $user = User::factory()->create();

        $this->postJson('/api/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'brand-new-password',
            'passwordConfirmation' => 'something-else',
        ])->assertUnprocessable()->assertJsonValidationErrors('passwordConfirmation');

        self::assertTrue(Hash::check('password', $user->refresh()->password));
    }

    #[Test]
    public function an_unknown_email_answers_exactly_like_a_wrong_token(): void
    {
        // This route is public: a different answer for an address without an account would reveal which
        // addresses have one.
        /** @var User $user */
        $user = User::factory()->create();
        $passwords = ['password' => 'brand-new-password', 'passwordConfirmation' => 'brand-new-password'];

        $unknown = $this->postJson('/api/reset-password', ['token' => 'any-token', 'email' => 'nobody@example.test'] + $passwords);
        $wrongToken = $this->postJson('/api/reset-password', ['token' => 'any-token', 'email' => $user->email] + $passwords);

        $unknown->assertUnprocessable()->assertJsonValidationErrors(['email' => __(Password::INVALID_TOKEN)]);
        self::assertSame($wrongToken->json(), $unknown->json());
    }
}
