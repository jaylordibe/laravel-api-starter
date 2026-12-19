<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Constants\UserConstant;
use App\Data\UpdatePasswordData;
use App\Data\UserData;
use App\Data\UserFilterData;
use App\Models\User;
use App\Utils\DatabaseUtil;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserRepository
{
    /**
     * Find user by id.
     */
    public function findById(int $id, array $relations = [], array $columns = ['*']): ?User
    {
        return User::with($relations)->where('id', $id)->first($columns);
    }

    /**
     * Find a user by id, or fail with a 404.
     *
     * @param  array<int, string>  $relations
     *
     * @throws ModelNotFoundException<User>
     */
    public function findOrFail(int $id, array $relations = []): User
    {
        return User::with($relations)->findOrFail($id);
    }

    /**
     * Create user.
     */
    public function create(UserData $userData, string $password): User
    {
        $user = new User;
        $user->first_name = $userData->firstName;
        $user->middle_name = $userData->middleName;
        $user->last_name = $userData->lastName;
        $user->username = $userData->username;
        $user->email = $userData->email;
        $user->email_verified_at = $userData->emailVerifiedAt;
        $user->password = Hash::make($password);
        $user->phone_number = $userData->phoneNumber;
        $user->gender = $userData->gender;
        $user->birthdate = $userData->birthdate;
        $user->timezone = $userData->timezone;
        $user->address = $userData->address;
        $user->save();

        return $user->refresh();
    }

    /**
     * Save user.
     */
    public function save(UserData $userData, ?User $user = null): User
    {
        $user ??= new User;
        $user->first_name = $userData->firstName;
        $user->middle_name = $userData->middleName;
        $user->last_name = $userData->lastName;
        $user->phone_number = $userData->phoneNumber;
        $user->gender = $userData->gender;
        $user->birthdate = $userData->birthdate;
        $user->timezone = $userData->timezone;
        $user->address = $userData->address;
        $user->save();

        return $user->refresh();
    }

    public function isEmailExists(string $email): bool
    {
        return User::withTrashed()->where('email', Str::lower(trim($email)))->exists();
    }

    public function isUsernameExists(string $username): bool
    {
        return User::withTrashed()->where('username', Str::lower(trim($username)))->exists();
    }

    /**
     * @return LengthAwarePaginator<User>
     */
    public function getPaginated(UserFilterData $userFilterData): LengthAwarePaginator
    {
        $userBuilder = User::query();

        if (! empty($userFilterData->meta->relations)) {
            $userBuilder->with($userFilterData->meta->relations);
        }

        if (! empty($userFilterData->roles)) {
            $userBuilder->whereHas('roles', function (Builder $roles) use ($userFilterData) {
                $roles->whereIn('name', $userFilterData->roles);
            });
        }

        if (! empty($userFilterData->meta->search)) {
            // whereLike is case-insensitive by default (ILIKE on PostgreSQL, where a
            // plain LIKE is case-sensitive). The term's own wildcards are escaped.
            $pattern = DatabaseUtil::containsPattern($userFilterData->meta->search);

            $userBuilder->where(function (Builder $searchBuilder) use ($pattern) {
                $searchBuilder->whereLike('first_name', $pattern)
                    ->orWhereLike('last_name', $pattern)
                    ->orWhereLike('username', $pattern)
                    ->orWhereLike('email', $pattern);
            });
        }

        if (! empty($userFilterData->meta->sortField)) {
            $userBuilder->orderBy($userFilterData->meta->sortField, $userFilterData->meta->sortDirection);
        }

        return $userBuilder->paginate($userFilterData->meta->perPage);
    }

    /**
     * Delete user.
     */
    public function delete(User $user): void
    {
        // One transaction with User's `deleted` hook, so a soft-deleted row never keeps its live identifiers.
        DB::transaction(fn () => $user->delete());
    }

    /**
     * Update username; null when another account already has it.
     */
    public function updateUsername(User $user, string $username): ?User
    {
        // Canonicalise BEFORE comparing. The model lower-cases on write, so the
        // stored value is canonical while the incoming one is raw — comparing them
        // directly meant submitting your OWN username in different case failed the
        // equality check, then matched yourself in the existence check below, and
        // returned "already taken" for a name you already own.
        $username = Str::lower(trim($username));

        if ($username === $user->username) {
            return $user;
        }

        if ($this->isUsernameExists($username)) {
            return null;
        }

        $user->username = $username;
        $user->save();

        return $user;
    }

    /**
     * Find user by id and lock the row until the surrounding transaction ends.
     */
    public function findByIdForUpdate(int $id): ?User
    {
        return User::where('id', $id)->lockForUpdate()->first();
    }

    /**
     * Record a requested email change. The current email stays active until the change is confirmed.
     *
     * Overwriting the token is what invalidates every link sent for an earlier request.
     */
    public function savePendingEmail(User $user, string $pendingEmail, string $tokenHash, Carbon $expiresAt): User
    {
        $user->pending_email = $pendingEmail;
        $user->pending_email_token = $tokenHash;
        $user->pending_email_expires_at = $expiresAt;
        $user->save();

        return $user->refresh();
    }

    /**
     * Discard a requested email change, which invalidates its link.
     *
     * Written to the row unconditionally, not from the model's dirty state: the caller's model may have
     * been loaded before a concurrent request recorded a pending change, and that change must still go.
     */
    public function clearPendingEmail(User $user): User
    {
        $columns = UserConstant::CLEARED_PENDING_EMAIL;

        // A query update bypasses the model's audit hook, hence the explicit updated_by.
        if (Auth::check()) {
            $columns['updated_by'] = Auth::id();
        }

        User::whereKey($user->id)->update($columns);

        return $user->refresh();
    }

    /**
     * Make the pending email the account's email. Opening the link proved the address, so it is verified.
     */
    public function applyPendingEmail(User $user): User
    {
        $user->email = $user->pending_email;
        $user->email_verified_at = now();
        $user->forceFill(UserConstant::CLEARED_PENDING_EMAIL);
        $user->save();

        return $user->refresh();
    }

    /**
     * Update user password, and discard any pending email change in the same statement.
     *
     * One UPDATE, so no email change request or confirmation can slip in between the new password and the
     * cancellation: both of those lock the row first (findByIdForUpdate) and so run wholly before or wholly
     * after it. A query update bypasses the model's audit hook, hence the explicit updated_by.
     */
    public function updatePassword(UpdatePasswordData $changePasswordData): ?User
    {
        $columns = ['password' => Hash::make($changePasswordData->password)] + UserConstant::CLEARED_PENDING_EMAIL;

        if (Auth::check()) {
            $columns['updated_by'] = Auth::id();
        }

        $isUpdated = User::whereKey($changePasswordData->userId)->update($columns) > 0;

        return $isUpdated ? $this->findById($changePasswordData->userId) : null;
    }

    /**
     * Update profile image.
     */
    public function updateProfileImage(User $user, string $profileImage): User
    {
        $user->profile_image = $profileImage;
        $user->save();

        return $user;
    }

    /**
     * Find user by username.
     */
    public function findByUsername(string $username, array $relations = [], array $columns = ['*']): ?User
    {
        return User::with($relations)->where('username', Str::lower(trim($username)))->first($columns);
    }

    /**
     * Find user by email.
     */
    public function findByEmail(string $email, array $relations = [], array $columns = ['*']): ?User
    {
        return User::with($relations)->where('email', Str::lower(trim($email)))->first($columns);
    }
}
