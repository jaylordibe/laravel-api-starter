<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\JobStatusRepository;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Imtigger\LaravelJobStatus\JobStatus;

class JobStatusService
{
    public function __construct(
        private readonly JobStatusRepository $jobStatusRepository
    ) {}

    /**
     * Get one of the user's job statuses by id.
     *
     * @throws ModelNotFoundException<JobStatus>
     */
    public function getById(int $id, int $userId): JobStatus
    {
        return $this->jobStatusRepository->findOrFail($id, $userId);
    }
}
