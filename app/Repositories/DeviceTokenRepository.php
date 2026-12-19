<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Data\DeviceTokenData;
use App\Data\DeviceTokenFilterData;
use App\Models\DeviceToken;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

class DeviceTokenRepository
{
    /**
     * Save device token.
     */
    public function save(DeviceTokenData $deviceTokenData, ?DeviceToken $deviceToken = null): DeviceToken
    {
        // The owner is set once, on create. An update never moves a device token to another user.
        if (empty($deviceToken)) {
            $deviceToken = new DeviceToken;
            $deviceToken->user_id = $deviceTokenData->userId;
        }

        $deviceToken->token = $deviceTokenData->token;
        $deviceToken->app_platform = $deviceTokenData->appPlatform;
        $deviceToken->device_type = $deviceTokenData->deviceType;
        $deviceToken->device_os = $deviceTokenData->deviceOs;
        $deviceToken->device_os_version = $deviceTokenData->deviceOsVersion;
        $deviceToken->save();

        return $deviceToken->refresh();
    }

    /**
     * Find one of the given user's own device tokens, or fail with a 404. Another user's token is
     * indistinguishable from a missing one.
     *
     * @param  array<int, string>  $relations
     *
     * @throws ModelNotFoundException<DeviceToken>
     */
    public function findOrFail(int $id, int $userId, array $relations = []): DeviceToken
    {
        return DeviceToken::with($relations)->where('user_id', $userId)->findOrFail($id);
    }

    /**
     * Get paginated device tokens.
     *
     *
     * @return LengthAwarePaginator<DeviceToken>
     */
    public function getPaginated(DeviceTokenFilterData $deviceTokenFilterData): LengthAwarePaginator
    {
        $deviceTokenBuilder = DeviceToken::query()->where('user_id', $deviceTokenFilterData->userId);

        if (! empty($deviceTokenFilterData->meta->relations)) {
            $deviceTokenBuilder->with($deviceTokenFilterData->meta->relations);
        }

        if (! empty($deviceTokenFilterData->appPlatform)) {
            $deviceTokenBuilder->where('app_platform', $deviceTokenFilterData->appPlatform);
        }

        if (! empty($deviceTokenFilterData->deviceType)) {
            $deviceTokenBuilder->where('device_type', $deviceTokenFilterData->deviceType);
        }

        if (! empty($deviceTokenFilterData->deviceOs)) {
            $deviceTokenBuilder->where('device_os', $deviceTokenFilterData->deviceOs);
        }

        if (! empty($deviceTokenFilterData->meta->sortField)) {
            $deviceTokenBuilder->orderBy($deviceTokenFilterData->meta->sortField, $deviceTokenFilterData->meta->sortDirection);
        }

        return $deviceTokenBuilder->paginate($deviceTokenFilterData->meta->perPage);
    }

    /**
     * Delete a device token.
     */
    public function delete(DeviceToken $deviceToken): void
    {
        $deviceToken->delete();
    }
}
