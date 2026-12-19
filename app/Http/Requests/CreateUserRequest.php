<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\CreateUserData;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CreateUserRequest extends BaseRequest
{
    /**
     * Creating a user needs CREATE_USER, checked before validation.
     */
    public function authorize(): bool
    {
        return Gate::allows(UserPermission::CREATE_USER);
    }

    /**
     * Prepare the data for validation. Emails are stored lower-cased (User::email), so compare them that way.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'firstName' => ['required', 'string'],
            'lastName' => ['required', 'string'],
            'email' => ['required', ...self::EMAIL_RULES, Rule::unique(User::class, 'email')],
            'phoneNumber' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8'],
            'passwordConfirmation' => ['required', 'same:password', 'min:8'],
            'role' => ['required', 'string', Rule::enum(UserRole::class)],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * Convert request to data.
     */
    public function toData(): CreateUserData
    {
        return new CreateUserData(
            firstName: $this->string('firstName')->toString(),
            lastName: $this->string('lastName')->toString(),
            email: $this->string('email')->toString(),
            phoneNumber: $this->string('phoneNumber')->toString(),
            password: $this->string('password')->toString(),
            role: $this->enum('role', UserRole::class)
        );
    }
}
