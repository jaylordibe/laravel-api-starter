<?php

declare(strict_types=1);

namespace App\Http\Requests;

class ResendEmailVerificationRequest extends BaseRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'email' => ['required', ...self::EMAIL_RULES],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [];
    }
}
