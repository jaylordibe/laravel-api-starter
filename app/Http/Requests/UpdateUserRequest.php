<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\UserData;
use App\Enums\Gender;
use App\Enums\UserPermission;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends BaseRequest
{
    /**
     * The same rules serve the caller's own profile and an admin's update of any user; only the latter
     * (the route with a {userId}) needs UPDATE_USER. Checked before validation.
     */
    public function authorize(): bool
    {
        return $this->route('userId') === null || Gate::allows(UserPermission::UPDATE_USER);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * One rule per column UserRepository::save() writes, and nothing else: identity, verification,
     * ownership and access-control fields are not read from this request at all. Input is trimmed and
     * blank strings become null before these rules run (Laravel's global input middleware), so
     * `required` rejects whitespace-only values. String limits match the `varchar(255)` columns;
     * address is `text`, capped so one profile cannot hold an unbounded value.
     */
    public function rules(): array
    {
        return [
            'firstName' => ['required', 'string', 'max:255'],
            'middleName' => ['nullable', 'string', 'max:255'],
            'lastName' => ['required', 'string', 'max:255'],
            'phoneNumber' => ['required', 'string', 'max:255'],
            'gender' => ['nullable', 'string', Rule::enum(Gender::class)],
            'birthdate' => ['required', 'date', 'after:1900-01-01', 'before_or_equal:today'],
            'timezone' => ['nullable', 'string', 'timezone:all'],
            'address' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Convert request to data.
     *
     * Username, email, verification and profile image have their own endpoints, so they are never
     * taken from this request; the repository does not write them on update either.
     */
    public function toData(): UserData
    {
        return new UserData(
            firstName: $this->string('firstName')->toString(),
            middleName: $this->filled('middleName') ? $this->string('middleName')->toString() : null,
            lastName: $this->string('lastName')->toString(),
            username: '',
            email: '',
            emailVerifiedAt: null,
            phoneNumber: $this->string('phoneNumber')->toString(),
            gender: $this->enum('gender', Gender::class),
            birthdate: $this->date('birthdate'),
            timezone: $this->filled('timezone') ? $this->string('timezone')->toString() : null,
            profileImage: null,
            address: $this->filled('address') ? $this->string('address')->toString() : null,
            meta: $this->getMetaData(),
            authUser: $this->getAuthUserData()
        );
    }
}
