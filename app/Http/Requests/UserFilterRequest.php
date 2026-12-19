<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\UserFilterData;
use App\Enums\UserPermission;
use Illuminate\Support\Facades\Gate;

class UserFilterRequest extends BaseRequest
{
    /**
     * {@inheritDoc}
     */
    protected const array SORTABLE_FIELDS = ['id', 'created_at', 'updated_at', 'first_name', 'last_name', 'username', 'email'];

    /**
     * Listing users needs READ_USER, checked before validation.
     */
    public function authorize(): bool
    {
        return Gate::allows(UserPermission::READ_USER);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'id' => ['nullable', 'integer'],
        ];
    }

    /**
     * Convert request to filter data.
     */
    public function toFilterData(): UserFilterData
    {
        return new UserFilterData(
            id: $this->has('id') ? $this->integer('id') : null,
            meta: $this->getMetaData(),
            authUser: $this->getAuthUserData()
        );
    }
}
