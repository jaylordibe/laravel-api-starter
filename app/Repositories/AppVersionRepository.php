<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Data\AppVersionData;
use App\Data\AppVersionFilterData;
use App\Enums\AppPlatform;
use App\Models\AppVersion;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

class AppVersionRepository
{
    /**
     * Save app version.
     */
    public function save(AppVersionData $appVersionData, ?AppVersion $appVersion = null): AppVersion
    {
        $appVersion ??= new AppVersion;
        $appVersion->version = $appVersionData->version;
        $appVersion->description = $appVersionData->description;
        $appVersion->platform = $appVersionData->platform;
        $appVersion->release_date = $appVersionData->releaseDate;
        $appVersion->download_url = $appVersionData->downloadUrl;
        $appVersion->force_update = $appVersionData->forceUpdate;
        $appVersion->save();

        return $appVersion->refresh();
    }

    /**
     * Find an app version by id, or fail with a 404.
     *
     * @param  array<int, string>  $relations
     *
     * @throws ModelNotFoundException<AppVersion>
     */
    public function findOrFail(int $id, array $relations = []): AppVersion
    {
        return AppVersion::with($relations)->findOrFail($id);
    }

    /**
     * Get paginated app versions.
     *
     *
     * @return LengthAwarePaginator<AppVersion>
     */
    public function getPaginated(AppVersionFilterData $appVersionFilterData): LengthAwarePaginator
    {
        $appVersionBuilder = AppVersion::query();

        if (! empty($appVersionFilterData->meta->relations)) {
            $appVersionBuilder->with($appVersionFilterData->meta->relations);
        }

        if (! empty($appVersionFilterData->platform)) {
            $appVersionBuilder->where('platform', $appVersionFilterData->platform);
        }

        if (! empty($appVersionFilterData->meta->sortField)) {
            $appVersionBuilder->orderBy($appVersionFilterData->meta->sortField, $appVersionFilterData->meta->sortDirection);
        }

        return $appVersionBuilder->paginate($appVersionFilterData->meta->perPage);
    }

    /**
     * Delete app version.
     */
    public function delete(AppVersion $appVersion): void
    {
        $appVersion->delete();
    }

    /**
     * Get latest app version.
     */
    public function getLatest(AppPlatform $platform): AppVersion
    {
        return AppVersion::where('platform', $platform)->orderBy('release_date', 'desc')->firstOrFail();
    }
}
