<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AuthRequest;
use App\Http\Requests\GenericRequest;
use App\Services\UserService;
use App\Utils\AppUtil;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\PersonalAccessTokenResult;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

class AuthController extends Controller
{
    public function __construct(private readonly UserService $userService)
    {
        $this->middleware('guest')->except(['signOut', 'signOutAll']);
    }

    /**
     * Log the user in to the application.
     */
    public function signIn(AuthRequest $request): JsonResponse
    {
        $authData = $request->toData();
        $identifierField = AppUtil::isValidEmail($authData->identifier) ? 'email' : 'username';
        // Lower-cased to match the canonical form User stores. Auth::attempt builds
        // its own WHERE clause straight from these credentials, so the model's
        // set-mutator never sees it — on PostgreSQL an un-normalised identifier is
        // a case-sensitive comparison and sign-in fails for the right password.
        $credentials = [
            $identifierField => Str::lower(trim($authData->identifier)),
            'password' => $authData->password,
        ];

        if (! Auth::attempt($credentials, $authData->remember)) {
            throw ValidationException::withMessages(['identifier' => __('auth.failed')]);
        }

        $user = Auth::user();

        if (empty($user->email_verified_at)) {
            // Only reachable with the right password, so it reveals nothing to someone guessing.
            throw new AccessDeniedHttpException('Your email address is not verified.');
        }

        /** @var PersonalAccessTokenResult $personalAccessTokenResult */
        $personalAccessTokenResult = $user->createToken(config('app.name'));

        $response = [
            'token' => $personalAccessTokenResult->accessToken,
            /**
             * Seconds until the token expires. There is no refresh flow: sign in again before then.
             */
            'expiresIn' => (int) $personalAccessTokenResult->expiresIn,
        ];

        return response()->json($response);
    }

    /**
     * Log the user out of the application.
     */
    public function signOut(GenericRequest $request): Response
    {
        $this->userService->revokeCurrentToken($request->user());

        return response()->noContent();
    }

    /**
     * Sign the user out of every session, including this one, and cancel any pending email change.
     *
     * @throws Throwable
     */
    public function signOutAll(GenericRequest $request): Response
    {
        $this->userService->signOutEverywhere(Auth::user());

        return response()->noContent();
    }
}
