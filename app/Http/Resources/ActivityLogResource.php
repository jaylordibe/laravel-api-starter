<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

/**
 * @mixin Activity
 */
class ActivityLogResource extends BaseResource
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

        // laravel-activitylog v5 records model diffs in `attribute_changes`. Not part of this response's
        // contract: a change log can carry any attribute of the logged model, including ones its own
        // Resource hides, so it is exposed only by deliberate design.
        unset($data['attributeChanges']);

        // Load the relations
        $data['user'] = new UserResource($this->whenLoaded('causer'));

        return $data;
    }
}
