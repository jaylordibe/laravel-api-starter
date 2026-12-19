<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\DeviceTokenData;
use App\Enums\AppPlatform;
use App\Enums\DeviceOs;
use App\Enums\DeviceType;
use Illuminate\Validation\Rule;

class UpdateDeviceTokenRequest extends BaseRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'appPlatform' => ['required', 'string', Rule::enum(AppPlatform::class)],
            'deviceType' => ['required', 'string', Rule::enum(DeviceType::class)],
            'deviceOs' => ['required', 'string', Rule::enum(DeviceOs::class)],
            'deviceOsVersion' => ['required', 'string'],
        ];
    }

    /**
     * Transform request to data object.
     */
    public function toData(): DeviceTokenData
    {
        return new DeviceTokenData(
            userId: $this->getAuthUserData()->id,
            token: $this->string('token')->toString(),
            appPlatform: $this->enum('appPlatform', AppPlatform::class),
            deviceType: $this->enum('deviceType', DeviceType::class),
            deviceOs: $this->enum('deviceOs', DeviceOs::class),
            deviceOsVersion: $this->string('deviceOsVersion')->toString(),
            authUser: $this->getAuthUserData(),
            meta: $this->getMetaData()
        );
    }
}
