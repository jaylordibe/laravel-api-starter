<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Data\MetaData;
use App\Data\UserData;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class BaseRequest extends FormRequest
{
    /**
     * Relations a client may eager-load through the 'relations' input. Empty by default: a request
     * opts in to each relation its Resource renders.
     *
     * @var array<int, string>
     */
    protected const array ALLOWED_RELATIONS = [];

    /**
     * Columns a client may sort by through the 'sortField' input. Never list a hidden column.
     *
     * @var array<int, string>
     */
    protected const array SORTABLE_FIELDS = [self::DEFAULT_SORT_FIELD];

    /**
     * The rules for any email input, after `required`/`nullable`. `email:filter` is the check sign-in uses to
     * route an identifier to the email column (AppUtil::isValidEmail), so an address accepted anywhere can
     * be signed in with; the `rfc` default accepts `someone@localhost`, which sign-in reads as a username.
     * 254 is the longest address SMTP can deliver to.
     *
     * @var array<int, string>
     */
    protected const array EMAIL_RULES = ['string', 'email:filter', 'max:254'];

    /**
     * The sort field when the client names none. Fixed: changing it reorders every list response.
     *
     * @var string
     */
    private const string DEFAULT_SORT_FIELD = 'created_at';

    /**
     * The sort direction when the client names none.
     *
     * @var string
     */
    private const string DEFAULT_SORT_DIRECTION = 'desc';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Transform input value to brick/math BigDecimal.
     */
    public function bigDecimal(string $key, ?BigDecimal $default = null): ?BigDecimal
    {
        if (! $this->has($key)) {
            return $default;
        }

        // rules() validates the format first, so anything refused here is a rule missing from the request:
        // refuse the input rather than store NULL in a money column (or fail on an array with a 500).
        $notANumber = ValidationException::withMessages([$key => "The {$key} field must be a number."]);
        $value = $this->input($key);

        // An explicit null, or an empty form field (ConvertEmptyStringsToNull), means "not given".
        if ($value === null) {
            return $default;
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw $notANumber;
        }

        // A JSON number arrives as a float: var_export() gives its shortest exact form, where a string
        // cast would round it to `precision` (14) significant digits.
        $value = trim(is_float($value) ? var_export($value, true) : (string) $value);

        if ($value === '') {
            return $default;
        }

        try {
            return BigDecimal::of($value);
        } catch (NumberFormatException|RoundingNecessaryException) {
            throw $notANumber;
        }
    }

    /**
     * Parse an optional date input (e.g. a list filter no rules() validate); unparseable input is a 422.
     *
     *
     * @throws ValidationException
     */
    public function validDate(string $key): ?Carbon
    {
        if (! $this->filled($key)) {
            return null;
        }

        try {
            if (! is_string($this->input($key))) {
                throw new InvalidFormatException('Not a string.');
            }

            return $this->date($key);
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages([$key => "The {$key} field must be a valid date."]);
        }
    }

    /**
     * Get array of ids from a string input separated by a given separator.
     *
     * @param  string  $key  The input key to retrieve the string from.
     * @param  string  $separator  The character that separates the ids in the string.
     * @param  array|null  $default  The default value to return if the input is empty or not present.
     * @return array|null An array of unique integer ids, or the default value if input is empty.
     */
    public function arrayIds(string $key, string $separator = ',', ?array $default = null): ?array
    {
        if (! $this->has($key)) {
            return $default;
        }

        return collect(explode($separator, $this->string($key)->toString()))
            ->map(fn (string $id) => trim($id))
            ->filter()
            ->unique()
            ->map(fn (string $id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * For pagination. Get the requested page number.
     */
    public function getPage(): int
    {
        return $this->integer('page') ?: 1;
    }

    /**
     * For pagination. Get the requested page limit.
     */
    public function getPerPage(int $maxPerPage = 1000): int
    {
        $perPage = $this->integer('perPage') ?: 10;

        // -1 is the documented "as many as allowed" sentinel.
        if ($perPage === -1) {
            return $maxPerPage;
        }

        // Capped at the maximum; zero or negative falls back to the default.
        if ($perPage < 1) {
            return 10;
        }

        return min($perPage, $maxPerPage);
    }

    /**
     * For pagination. Get the requested page offset.
     */
    public function getPageOffset(): int
    {
        $offset = $this->integer('offset');

        return $offset ?: ($this->getPage() - 1) * $this->getPerPage();
    }

    /**
     * Parse the 'relations' input into relation names for Eloquent's `with()`.
     *
     * Accepts a pipe-separated string ("causer|subject") or an array. Only names in ALLOWED_RELATIONS pass.
     *
     * @return array<int, string>
     *
     * @throws ValidationException
     */
    public function getRelations(): array
    {
        if (! $this->filled('relations')) {
            return [];
        }

        $data = $this->input('relations');
        $relationNames = is_string($data) ? explode('|', $data) : $data;

        if (! is_array($relationNames)) {
            throw ValidationException::withMessages(['relations' => 'The requested relation is not supported.']);
        }

        foreach ($relationNames as $relationName) {
            if (! is_string($relationName) || ! in_array($relationName, static::ALLOWED_RELATIONS, true)) {
                throw ValidationException::withMessages(['relations' => 'The requested relation is not supported.']);
            }
        }

        return array_values(array_unique($relationNames));
    }

    /**
     * Get columns for database query.
     *
     * Client-selected columns are not supported.
     *
     * @return array<int, string>
     *
     * @throws ValidationException
     */
    public function getColumns(): array
    {
        if ($this->filled('columns')) {
            throw ValidationException::withMessages(['columns' => 'Column selection is not supported.']);
        }

        return ['*'];
    }

    /**
     * Get the field to sort by, limited to the request's SORTABLE_FIELDS.
     *
     * @throws ValidationException
     */
    public function getSortField(): string
    {
        if (! $this->filled('sortField')) {
            return self::DEFAULT_SORT_FIELD;
        }

        $sortField = $this->input('sortField');

        if (! is_string($sortField) || ! in_array($sortField, static::SORTABLE_FIELDS, true)) {
            throw ValidationException::withMessages(['sortField' => 'The requested sort field is not supported.']);
        }

        return $sortField;
    }

    /**
     * Get the sort direction: asc or desc.
     *
     * @throws ValidationException
     */
    public function getSortDirection(): string
    {
        if (! $this->filled('sortDirection')) {
            return self::DEFAULT_SORT_DIRECTION;
        }

        $sortDirection = $this->input('sortDirection');
        $sortDirection = is_string($sortDirection) ? strtolower($sortDirection) : null;

        if (! in_array($sortDirection, ['asc', 'desc'], true)) {
            throw ValidationException::withMessages(['sortDirection' => 'The sort direction must be asc or desc.']);
        }

        return $sortDirection;
    }

    /**
     * Get request meta data.
     *
     * @throws ValidationException
     */
    public function getMetaData(): MetaData
    {
        // Relations, columns and sorting only apply to reads; a write ignores them.
        $isRead = $this->isMethod('GET');

        return new MetaData(
            headers: $this->header(),
            filters: $this->array('filters'),
            ip: $this->ip(),
            search: $this->string('search')->toString(),
            relations: $isRead ? $this->getRelations() : [],
            columns: $isRead ? $this->getColumns() : ['*'],
            groupBy: $this->string('groupBy')->toString(),
            sortField: $isRead ? $this->getSortField() : self::DEFAULT_SORT_FIELD,
            sortDirection: $isRead ? $this->getSortDirection() : self::DEFAULT_SORT_DIRECTION,
            page: $this->getPage(),
            perPage: $this->getPerPage(),
            offset: $this->getPageOffset()
        );
    }

    /**
     * Get auth user data.
     */
    public function getAuthUserData(): ?UserData
    {
        /** @var User|null $authUser */
        $authUser = Auth::user();

        if ($authUser === null) {
            return null;
        }

        return new UserData(
            firstName: $authUser->first_name,
            middleName: $authUser->middle_name,
            lastName: $authUser->last_name,
            username: $authUser->username,
            email: $authUser->email,
            emailVerifiedAt: $authUser->email_verified_at,
            phoneNumber: $authUser->phone_number,
            gender: $authUser->gender,
            birthdate: $authUser->birthdate,
            timezone: $authUser->timezone,
            profileImage: $authUser->profile_image,
            address: $authUser->address,
            roles: $authUser->getRoleNames()->toArray(),
            permissions: $authUser->getAllPermissions()->pluck('name')->toArray(),
            id: $authUser->id,
            createdAt: $authUser->created_at,
            updatedAt: $authUser->updated_at
        );
    }
}
