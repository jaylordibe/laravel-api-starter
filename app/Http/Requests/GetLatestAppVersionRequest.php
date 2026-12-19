<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AppPlatform;
use Illuminate\Validation\Rule;

class GetLatestAppVersionRequest extends BaseRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'platform' => ['required', 'string', Rule::enum(AppPlatform::class)],
        ];
    }

    /**
     * The platform to look up.
     */
    public function platform(): AppPlatform
    {
        return $this->enum('platform', AppPlatform::class);
    }
}
