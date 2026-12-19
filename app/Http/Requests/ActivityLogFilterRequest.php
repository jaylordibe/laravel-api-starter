<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\ActivityFilterData;
use App\Enums\ActivityLogType;
use Illuminate\Validation\Rule;

class ActivityLogFilterRequest extends BaseRequest
{
    /**
     * {@inheritDoc}
     */
    protected const array ALLOWED_RELATIONS = ['causer'];

    /**
     * {@inheritDoc}
     */
    protected const array SORTABLE_FIELDS = ['id', 'created_at', 'updated_at', 'log_name'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'id' => ['nullable', 'integer'],
            'userId' => ['nullable', 'integer'],
            'type' => ['nullable', 'string', Rule::enum(ActivityLogType::class)],
            'startDate' => ['nullable', 'date'],
            'endDate' => ['nullable', 'date'],
        ];
    }

    /**
     * Transform request to filter data object.
     */
    public function toFilterData(): ActivityFilterData
    {
        // The caller's own logs unless another user is asked for (authorized in ActivityLogService).
        $requestedUserId = $this->integer('userId');

        return new ActivityFilterData(
            userId: $requestedUserId > 0 ? $requestedUserId : $this->getAuthUserData()->id,
            type: $this->string('type')->toString(),
            startDate: $this->validDate('startDate'),
            endDate: $this->validDate('endDate'),
            id: $this->has('id') ? $this->integer('id') : null,
            authUser: $this->getAuthUserData(),
            meta: $this->getMetaData()
        );
    }
}
