<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\UpdatePasswordData;
use App\Enums\UserPermission;
use Illuminate\Support\Facades\Gate;

class UpdatePasswordRequest extends BaseRequest
{
    /**
     * The same rules serve your own password (`users/auth/password`, or your own `{userId}`) and an
     * admin reset of someone else's, which needs UPDATE_USER. Checked before validation.
     */
    public function authorize(): bool
    {
        return ! $this->isForAnotherUser() || Gate::allows(UserPermission::UPDATE_USER);
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'min:8'],
            'passwordConfirmation' => ['required', 'same:password', 'min:8'],
            // Required when changing your own password; a missing or wrong value is a 422 on this field.
            'currentPassword' => ['nullable', 'string'],
        ];
    }

    /**
     * Convert request to data.
     */
    public function toData(): UpdatePasswordData
    {
        return new UpdatePasswordData(
            userId: $this->targetUserId(),
            password: $this->string('password')->toString(),
            passwordConfirmation: $this->string('passwordConfirmation')->toString(),
            currentPassword: $this->string('currentPassword')->toString(),
        );
    }

    /**
     * Whether the route names a user other than the caller.
     */
    public function isForAnotherUser(): bool
    {
        return $this->targetUserId() !== $this->getAuthUserData()->id;
    }

    /**
     * The user whose password changes: the route's {userId} (digits only, `whereNumber`), else the caller.
     */
    private function targetUserId(): int
    {
        $routeUserId = $this->route('userId');

        return $routeUserId === null ? $this->getAuthUserData()->id : (int) $routeUserId;
    }
}
