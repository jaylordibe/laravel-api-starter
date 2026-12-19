<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserPermission;
use App\Exceptions\InvalidVerificationLinkException;
use App\Http\Requests\ConfirmEmailChangeRequest;
use App\Http\Requests\CreateUserRequest;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\GenericRequest;
use App\Http\Requests\ResendEmailVerificationRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Http\Requests\SignUpUserRequest;
use App\Http\Requests\UpdateEmailRequest;
use App\Http\Requests\UpdatePasswordRequest;
use App\Http\Requests\UpdateProfileImageRequest;
use App\Http\Requests\UpdateUsernameRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Requests\UserFilterRequest;
use App\Http\Resources\UserResource;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    public function __construct(
        private readonly UserService $userService
    ) {}

    /**
     * Sign up a new user.
     */
    public function signUp(SignUpUserRequest $request): JsonResponse
    {
        $this->userService->signUp($request->toData());

        return response()->json(['message' => 'Sign up successful. Please check your email for verification link.'], Response::HTTP_CREATED);
    }

    /**
     * Verify user email.
     *
     * Opened from the emailed link with no signed-in user, so the signed URL is the credential.
     *
     *
     * @throws InvalidVerificationLinkException
     */
    public function verifyEmail(GenericRequest $request, int $userId): RedirectResponse
    {
        if (! $request->hasValidSignature()) {
            throw new InvalidVerificationLinkException;
        }

        $this->userService->verifyEmail($userId, $request->string('hash')->toString());

        // Opened in a browser, so land on the client app, like Breeze's API kit.
        return redirect()->away(config('custom.app_frontend_url').'/?verified=1');
    }

    /**
     * Send a password reset link. The answer is the same whether or not the email has an account.
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->userService->sendPasswordResetLink($request->string('email')->toString());

        return response()->json(['message' => 'If that email has an account, a reset link has been sent.']);
    }

    /**
     * Reset the password with the token from the emailed link.
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $this->userService->resetPassword($request->toData());

        return response()->json(['message' => 'Password reset successfully.']);
    }

    /**
     * Send a new email verification link, for a user whose link expired or never arrived.
     *
     * The answer is the same whether or not the address has an unverified account.
     */
    public function resendEmailVerification(ResendEmailVerificationRequest $request): JsonResponse
    {
        $this->userService->resendEmailVerification($request->string('email')->toString());

        return response()->json(['message' => 'If that email needs verification, a new link has been sent.']);
    }

    /**
     * Get the authenticated user.
     */
    public function getAuthUser(GenericRequest $request): UserResource
    {
        return new UserResource($this->userService->getById($request->getAuthUserData()->id, ['roles', 'permissions']));
    }

    public function updateAuthUserInfo(UpdateUserRequest $request): UserResource
    {
        return new UserResource($this->userService->update($request->getAuthUserData()->id, $request->toData()));
    }

    public function deleteAuthUser(GenericRequest $request): Response
    {
        $this->userService->delete($request->getAuthUserData()->id);

        return response()->noContent();
    }

    /**
     * Update auth user's username.
     */
    public function updateAuthUsername(UpdateUsernameRequest $request): UserResource
    {
        return new UserResource($this->userService->updateUsername($request->getAuthUserData()->id, $request->string('username')->toString()));
    }

    /**
     * Request a change of the auth user's email.
     *
     * Needs the current password. The email does not change yet: a confirmation link to
     * `APP_FRONTEND_URL/confirm-email-change?userId=…&token=…` goes to the new address, a notice goes to
     * the current one, and the user is returned with `pendingEmail` (string) and `pendingEmailExpiresAt`
     * (ISO date-time) set. Both are null on any record but your own, and once the change expires
     * (`auth.verification.expire`).
     * To resend, submit the same address again: that issues a new link and the old one stops working.
     * Submitting the current email cancels any pending change and sends nothing.
     *
     * 422 with `errors.currentPassword` (`The current password is incorrect.`), `errors.email` (`The email
     * has already been taken.`) or another field's validation message. 429 once the same user exceeds the `step-up` limit, which the password routes share.
     */
    public function updateAuthUserEmail(UpdateEmailRequest $request): UserResource
    {
        return new UserResource($this->userService->requestEmailChange($request->toData()));
    }

    /**
     * Cancel the auth user's pending email change. Its link stops working.
     */
    public function cancelAuthUserEmailChange(GenericRequest $request): UserResource
    {
        return new UserResource($this->userService->cancelEmailChange($request->getAuthUserData()->id));
    }

    /**
     * Confirm an email change with the token from the link sent to the new address, then sign out every
     * session.
     *
     * Public: the client app's `/confirm-email-change` page posts the `userId` and `token` from its query
     * string, after an explicit click (never on page load, or a mail scanner rendering the page confirms it).
     *
     * Success revokes every session, so a signed-in client gets 401 on its next call: send the user to sign
     * in with the new address. A 422 with `errors.token` means the link cannot be used — wrong, expired, replaced, cancelled,
     * already used, or the address was taken since — and the client should offer to request a new change. A
     * retried confirmation whose first response was lost also answers that 422, though the change was applied.
     */
    public function confirmEmailChange(ConfirmEmailChangeRequest $request): JsonResponse
    {
        $this->userService->confirmEmailChange($request->integer('userId'), $request->string('token')->toString());

        return response()->json(['message' => 'Email changed. Please sign in with your new email address.']);
    }

    /**
     * Update auth user's password.
     */
    public function updateAuthUserPassword(UpdatePasswordRequest $request): Response
    {
        $this->userService->updatePassword($request->toData());

        return response()->noContent();
    }

    /**
     * Update user password.
     */
    public function updatePassword(UpdatePasswordRequest $request, int $userId): Response
    {
        $this->userService->updatePassword($request->toData());

        return response()->noContent();
    }

    /**
     * Update auth user's profile image.
     *
     * The file is validated in UpdateProfileImageRequest — type, real image
     * content, dimensions and size. It used to arrive through a GenericRequest
     * with no rules at all, and the only check was a hand-rolled "is it empty"
     * branch here, which is both an unvalidated upload and a controller doing
     * validation. Both are now gone: a missing or invalid file fails in the Form
     * Request and returns the same 422 shape as every other validation failure.
     */
    public function updateAuthUserProfileImage(UpdateProfileImageRequest $request): UserResource
    {
        return new UserResource($this->userService->updateProfileImage(
            $request->getAuthUserData()->id,
            $request->getProfileImage()
        ));
    }

    public function create(CreateUserRequest $request): JsonResponse
    {
        return (new UserResource($this->userService->create($request->toData())))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function getPaginated(UserFilterRequest $request): AnonymousResourceCollection
    {
        return UserResource::collection($this->userService->getPaginated($request->toFilterData()));
    }

    public function getById(GenericRequest $request, int $userId): UserResource
    {
        Gate::authorize(UserPermission::READ_USER);

        return new UserResource($this->userService->getById($userId, $request->getRelations()));
    }

    public function update(UpdateUserRequest $request, int $userId): UserResource
    {
        return new UserResource($this->userService->update($userId, $request->toData()));
    }

    public function delete(GenericRequest $request, int $userId): Response
    {
        Gate::authorize(UserPermission::DELETE_USER);

        $this->userService->delete($userId);

        return response()->noContent();
    }
}
