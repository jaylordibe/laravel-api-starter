<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\ActivityData;
use App\Enums\ActivityLogType;
use App\Enums\AppPlatform;
use Illuminate\Validation\Rule;

class CreateActivityLogRequest extends BaseRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'logName' => ['required', 'string', Rule::enum(ActivityLogType::class)],
            'description' => ['required', 'string'],
            'properties' => ['required'],
            'properties.platform' => ['required', 'string', Rule::enum(AppPlatform::class)],
        ];
    }

    /**
     * Transform request to data object.
     */
    public function toData(): ActivityData
    {
        return new ActivityData(
            userId: $this->getAuthUserData()->id,
            logName: $this->string('logName')->toString(),
            description: $this->string('description')->toString(),
            properties: $this->array('properties'),
            authUser: $this->getAuthUserData(),
            meta: $this->getMetaData()
        );
    }
}
