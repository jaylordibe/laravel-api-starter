<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GenericRequest;
use App\Http\Resources\JobStatusResource;
use App\Services\JobStatusService;
use Illuminate\Routing\Controller;

class JobStatusController extends Controller
{
    public function __construct(
        private readonly JobStatusService $jobStatusService
    ) {}

    /**
     * Get one of the caller's job statuses by id.
     */
    public function getById(GenericRequest $request, int $jobStatusId): JobStatusResource
    {
        return new JobStatusResource($this->jobStatusService->getById($jobStatusId, $request->getAuthUserData()->id));
    }
}
