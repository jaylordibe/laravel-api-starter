<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\AppVersionFilterData;
use App\Enums\AppPlatform;
use Illuminate\Validation\Rule;

class AppVersionFilterRequest extends BaseRequest
{
    /**
     * {@inheritDoc}
     */
    protected const array SORTABLE_FIELDS = ['id', 'created_at', 'updated_at', 'version', 'platform', 'release_date', 'force_update'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'id' => ['nullable', 'integer'],
            'version' => ['nullable', 'string'],
            'platform' => ['nullable', 'string', Rule::enum(AppPlatform::class)],
            'releaseDateStart' => ['nullable', 'date'],
            'releaseDateEnd' => ['nullable', 'date'],
            'forceUpdate' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Transform request to filter data object.
     */
    public function toFilterData(): AppVersionFilterData
    {
        return new AppVersionFilterData(
            version: $this->string('version')->toString(),
            platform: $this->enum('platform', AppPlatform::class),
            releaseDateStart: $this->validDate('releaseDateStart'),
            releaseDateEnd: $this->validDate('releaseDateEnd'),
            forceUpdate: $this->has('forceUpdate') ? $this->boolean('forceUpdate') : null,
            id: $this->has('id') ? $this->integer('id') : null,
            authUser: $this->getAuthUserData(),
            meta: $this->getMetaData()
        );
    }
}
