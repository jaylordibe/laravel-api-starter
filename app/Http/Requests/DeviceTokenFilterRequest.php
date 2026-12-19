<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\DeviceTokenFilterData;
use App\Enums\AppPlatform;
use App\Enums\DeviceOs;
use App\Enums\DeviceType;
use Illuminate\Validation\Rule;

class DeviceTokenFilterRequest extends BaseRequest
{
    /**
     * {@inheritDoc}
     */
    protected const array SORTABLE_FIELDS = ['id', 'created_at', 'updated_at', 'app_platform', 'device_type', 'device_os', 'device_os_version'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'id' => ['nullable', 'integer'],
            'appPlatform' => ['nullable', 'string', Rule::enum(AppPlatform::class)],
            'deviceType' => ['nullable', 'string', Rule::enum(DeviceType::class)],
            'deviceOs' => ['nullable', 'string', Rule::enum(DeviceOs::class)],
            'deviceOsVersion' => ['nullable', 'string'],
        ];
    }

    /**
     * Transform request to filter data object.
     */
    public function toFilterData(): DeviceTokenFilterData
    {
        return new DeviceTokenFilterData(
            userId: $this->getAuthUserData()->id,
            appPlatform: $this->enum('appPlatform', AppPlatform::class),
            deviceType: $this->enum('deviceType', DeviceType::class),
            deviceOs: $this->enum('deviceOs', DeviceOs::class),
            deviceOsVersion: $this->string('deviceOsVersion')->toString(),
            id: $this->has('id') ? $this->integer('id') : null,
            authUser: $this->getAuthUserData(),
            meta: $this->getMetaData()
        );
    }
}
