<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Constants\DatabaseTableConstant;
use App\Data\AppVersionData;
use App\Enums\AppPlatform;
use App\Enums\UserPermission;
use App\Rules\UtcIsoStringRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateAppVersionRequest extends BaseRequest
{
    /**
     * Checked before validation, so a caller without the permission learns nothing about the input rules.
     */
    public function authorize(): bool
    {
        return Gate::allows(UserPermission::UPDATE_APP_VERSION);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'version' => [
                'required',
                'string',
                Rule::unique(DatabaseTableConstant::APP_VERSIONS)->where('platform', $this->input('platform'))->withoutTrashed()->ignore($this->route('appVersionId')),
            ],
            'description' => ['nullable', 'string'],
            'platform' => ['required', 'string', Rule::enum(AppPlatform::class)],
            'releaseDate' => ['required', 'date', new UtcIsoStringRule],
            'downloadUrl' => ['nullable', 'url'],
            'forceUpdate' => ['required', 'boolean'],
        ];
    }

    /**
     * Transform request to data object.
     */
    public function toData(): AppVersionData
    {
        return new AppVersionData(
            version: $this->string('version')->toString(),
            description: $this->string('description')->toString(),
            platform: $this->enum('platform', AppPlatform::class),
            releaseDate: $this->date('releaseDate'),
            downloadUrl: $this->string('downloadUrl')->toString(),
            forceUpdate: $this->boolean('forceUpdate'),
            authUser: $this->getAuthUserData(),
            meta: $this->getMetaData()
        );
    }
}
