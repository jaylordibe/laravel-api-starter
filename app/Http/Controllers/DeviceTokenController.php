<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CreateDeviceTokenRequest;
use App\Http\Requests\DeviceTokenFilterRequest;
use App\Http\Requests\GenericRequest;
use App\Http\Requests\UpdateDeviceTokenRequest;
use App\Http\Resources\DeviceTokenResource;
use App\Services\DeviceTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

class DeviceTokenController extends Controller
{
    public function __construct(
        private readonly DeviceTokenService $deviceTokenService
    ) {}

    /**
     * Create a device token.
     */
    public function create(CreateDeviceTokenRequest $request): JsonResponse
    {
        return (new DeviceTokenResource($this->deviceTokenService->create($request->toData())))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Get paginated device tokens.
     */
    public function getPaginated(DeviceTokenFilterRequest $request): AnonymousResourceCollection
    {
        return DeviceTokenResource::collection($this->deviceTokenService->getPaginated($request->toFilterData()));
    }

    /**
     * Get a device token by id.
     */
    public function getById(GenericRequest $request, int $deviceTokenId): DeviceTokenResource
    {
        return new DeviceTokenResource($this->deviceTokenService->getById($deviceTokenId, $request->getAuthUserData()->id, $request->getRelations()));
    }

    /**
     * Update a device token.
     */
    public function update(UpdateDeviceTokenRequest $request, int $deviceTokenId): DeviceTokenResource
    {
        return new DeviceTokenResource($this->deviceTokenService->update($deviceTokenId, $request->toData()));
    }

    /**
     * Delete a device token.
     */
    public function delete(GenericRequest $request, int $deviceTokenId): Response
    {
        $this->deviceTokenService->delete($deviceTokenId, $request->getAuthUserData()->id);

        return response()->noContent();
    }
}
