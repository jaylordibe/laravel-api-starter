<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserPermission;
use App\Http\Requests\AppVersionFilterRequest;
use App\Http\Requests\CreateAppVersionRequest;
use App\Http\Requests\GenericRequest;
use App\Http\Requests\GetLatestAppVersionRequest;
use App\Http\Requests\UpdateAppVersionRequest;
use App\Http\Resources\AppVersionResource;
use App\Services\AppVersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

class AppVersionController extends Controller
{
    public function __construct(
        private readonly AppVersionService $appVersionService
    ) {}

    /**
     * Create an app version.
     */
    public function create(CreateAppVersionRequest $request): JsonResponse
    {
        return (new AppVersionResource($this->appVersionService->create($request->toData())))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Get paginated app versions.
     */
    public function getPaginated(AppVersionFilterRequest $request): AnonymousResourceCollection
    {
        return AppVersionResource::collection($this->appVersionService->getPaginated($request->toFilterData()));
    }

    /**
     * Get an app version by id.
     */
    public function getById(GenericRequest $request, int $appVersionId): AppVersionResource
    {
        return new AppVersionResource($this->appVersionService->getById($appVersionId, $request->getRelations()));
    }

    /**
     * Update an app version.
     */
    public function update(UpdateAppVersionRequest $request, int $appVersionId): AppVersionResource
    {
        return new AppVersionResource($this->appVersionService->update($appVersionId, $request->toData()));
    }

    /**
     * Delete an app version.
     */
    public function delete(int $appVersionId): Response
    {
        Gate::authorize(UserPermission::DELETE_APP_VERSION);

        $this->appVersionService->delete($appVersionId);

        return response()->noContent();
    }

    /**
     * Get the latest app version for a platform; 404 when the platform has none yet.
     */
    public function getLatest(GetLatestAppVersionRequest $request): AppVersionResource
    {
        return new AppVersionResource($this->appVersionService->getLatest($request->platform()));
    }
}
