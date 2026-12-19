<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Imtigger\LaravelJobStatus\JobStatus;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class JobStatusFeatureTest extends TestCase
{
    private string $resource = '/api/job-statuses';

    #[Test]
    public function a_job_status_is_returned_by_id(): void
    {
        $admin = $this->actingAsSystemAdmin();
        $jobStatus = JobStatus::query()->create([
            'user_id' => $admin->id,
            'type' => 'App\\Jobs\\ExampleJob',
            'status' => JobStatus::STATUS_EXECUTING,
            'progress_now' => 25,
            'progress_max' => 100,
        ]);

        $this->getJson("{$this->resource}/{$jobStatus->id}")
            ->assertOk()
            ->assertJson(['data' => [
                'id' => $jobStatus->id,
                'status' => JobStatus::STATUS_EXECUTING,
                'progressNow' => 25,
                'progressMax' => 100,
            ]]);
    }

    #[Test]
    public function a_missing_job_status_is_the_standard_not_found(): void
    {
        $this->actingAsSystemAdmin();

        $this->getJson("{$this->resource}/999999")
            ->assertNotFound()
            ->assertExactJson(['message' => 'Record not found.']);
    }

    #[Test]
    public function a_non_numeric_id_is_not_routed(): void
    {
        $this->actingAsSystemAdmin();

        $this->getJson("{$this->resource}/abc")->assertNotFound();
    }

    #[Test]
    public function another_users_or_an_ownerless_job_status_is_not_found(): void
    {
        /** @var User $owner */
        $owner = User::factory()->create();
        $ownedByOther = JobStatus::query()->create(['user_id' => $owner->id, 'type' => 'App\\Jobs\\ExampleJob']);
        $ownerless = JobStatus::query()->create(['type' => 'App\\Jobs\\ExampleJob']);
        Passport::actingAs(User::factory()->create());

        foreach ([$ownedByOther, $ownerless] as $jobStatus) {
            $this->getJson("{$this->resource}/{$jobStatus->id}")
                ->assertNotFound()
                ->assertExactJson(['message' => 'Record not found.']);
        }
    }
}
