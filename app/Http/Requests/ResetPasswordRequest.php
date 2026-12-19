<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\ResetPasswordData;

class ResetPasswordRequest extends BaseRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'email' => ['required', ...self::EMAIL_RULES],
            'password' => ['required', 'string', 'min:8'],
            'passwordConfirmation' => ['required', 'same:password'],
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
    public function toData(): ResetPasswordData
    {
        return new ResetPasswordData(
            email: $this->string('email')->toString(),
            token: $this->string('token')->toString(),
            password: $this->string('password')->toString()
        );
    }
}
