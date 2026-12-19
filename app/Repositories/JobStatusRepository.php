<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Imtigger\LaravelJobStatus\JobStatus;

class JobStatusRepository
{
    /**
     * Find one of the given user's job statuses, or fail with a 404. Another user's job status is
     * indistinguishable from a missing one.
     *
     * @throws ModelNotFoundException<JobStatus>
     */
    public function findOrFail(int $id, int $userId): JobStatus
    {
        return JobStatus::where('user_id', $userId)->findOrFail($id);
    }
}
