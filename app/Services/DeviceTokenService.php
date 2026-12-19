<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\DeviceTokenData;
use App\Data\DeviceTokenFilterData;
use App\Models\DeviceToken;
use App\Repositories\DeviceTokenRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

class DeviceTokenService
{
    public function __construct(
        private readonly DeviceTokenRepository $deviceTokenRepository
    ) {}

    /**
     * Create a device token.
     */
    public function create(DeviceTokenData $deviceTokenData): DeviceToken
    {
        return $this->deviceTokenRepository->save($deviceTokenData);
    }

    /**
     * Get paginated device tokens.
     *
     * @return LengthAwarePaginator<DeviceToken>
     */
    public function getPaginated(DeviceTokenFilterData $deviceTokenFilterData): LengthAwarePaginator
    {
        return $this->deviceTokenRepository->getPaginated($deviceTokenFilterData);
    }

    /**
     * Get one of the user's device tokens by id.
     *
     * @param  array<int, string>  $relations
     *
     * @throws ModelNotFoundException<DeviceToken>
     */
    public function getById(int $id, int $userId, array $relations = []): DeviceToken
    {
        return $this->deviceTokenRepository->findOrFail($id, $userId, $relations);
    }

    /**
     * Update one of the user's device tokens.
     *
     * @throws ModelNotFoundException<DeviceToken>
     */
    public function update(int $id, DeviceTokenData $deviceTokenData): DeviceToken
    {
        $deviceToken = $this->deviceTokenRepository->findOrFail($id, $deviceTokenData->userId);

        return $this->deviceTokenRepository->save($deviceTokenData, $deviceToken);
    }

    /**
     * Delete one of the user's device tokens.
     *
     * @throws ModelNotFoundException<DeviceToken>
     */
    public function delete(int $id, int $userId): void
    {
        $this->deviceTokenRepository->delete($this->deviceTokenRepository->findOrFail($id, $userId));
    }
}
