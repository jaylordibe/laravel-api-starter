<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\AppVersionData;
use App\Data\AppVersionFilterData;
use App\Enums\AppPlatform;
use App\Models\AppVersion;
use App\Repositories\AppVersionRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

class AppVersionService
{
    public function __construct(
        private readonly AppVersionRepository $appVersionRepository
    ) {}

    /**
     * Create an app version. The version is unique per platform; the request validates that.
     */
    public function create(AppVersionData $appVersionData): AppVersion
    {
        return $this->appVersionRepository->save($appVersionData);
    }

    /**
     * Get paginated app versions.
     *
     * @return LengthAwarePaginator<AppVersion>
     */
    public function getPaginated(AppVersionFilterData $appVersionFilterData): LengthAwarePaginator
    {
        return $this->appVersionRepository->getPaginated($appVersionFilterData);
    }

    /**
     * Get an app version by id.
     *
     * @param  array<int, string>  $relations
     *
     * @throws ModelNotFoundException<AppVersion>
     */
    public function getById(int $id, array $relations = []): AppVersion
    {
        return $this->appVersionRepository->findOrFail($id, $relations);
    }

    /**
     * Update an app version.
     *
     * @throws ModelNotFoundException<AppVersion>
     */
    public function update(int $id, AppVersionData $appVersionData): AppVersion
    {
        $appVersion = $this->appVersionRepository->findOrFail($id);

        return $this->appVersionRepository->save($appVersionData, $appVersion);
    }

    /**
     * Delete an app version.
     *
     * @throws ModelNotFoundException<AppVersion>
     */
    public function delete(int $id): void
    {
        $this->appVersionRepository->delete($this->appVersionRepository->findOrFail($id));
    }

    /**
     * Get the latest app version for a platform.
     *
     * @throws ModelNotFoundException<AppVersion>
     */
    public function getLatest(AppPlatform $platform): AppVersion
    {
        return $this->appVersionRepository->getLatest($platform);
    }
}
