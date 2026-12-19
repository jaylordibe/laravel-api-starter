<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\AuthData;

class AuthRequest extends BaseRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'identifier' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [
            'identifier.required' => 'Username or email is required.',
            'password.required' => 'Password is required.',
        ];
    }

    /**
     * Convert request to data.
     */
    public function toData(): AuthData
    {
        return new AuthData(
            identifier: $this->string('identifier')->toString(),
            password: $this->string('password')->toString(),
            remember: $this->boolean('remember')
        );
    }
}
