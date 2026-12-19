<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ActivityLogFilterRequest;
use App\Http\Requests\CreateActivityLogRequest;
use App\Http\Resources\ActivityLogResource;
use App\Services\ActivityLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

class ActivityLogController extends Controller
{
    public function __construct(
        private readonly ActivityLogService $activityService
    ) {}

    /**
     * Create an activity.
     */
    public function create(CreateActivityLogRequest $request): JsonResponse
    {
        return (new ActivityLogResource($this->activityService->create($request->toData())))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Get paginated activities.
     */
    public function getPaginated(ActivityLogFilterRequest $request): AnonymousResourceCollection
    {
        return ActivityLogResource::collection($this->activityService->getPaginated($request->toFilterData()));
    }
}
