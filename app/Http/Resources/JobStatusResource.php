<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Imtigger\LaravelJobStatus\JobStatus;

/**
 * @mixin JobStatus
 */
class JobStatusResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Load the attributes
        $data = parent::transformAttributes();

        // Load the relations

        return $data;
    }
}
