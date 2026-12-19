<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum UserPermission: string
{
    use EnumTrait;

    case CREATE_USER = 'create_user';
    case READ_USER = 'read_user';
    case UPDATE_USER = 'update_user';
    case DELETE_USER = 'delete_user';
    case CREATE_APP_VERSION = 'create_app_version';
    case UPDATE_APP_VERSION = 'update_app_version';
    case DELETE_APP_VERSION = 'delete_app_version';
    case READ_ACTIVITY_LOG = 'read_activity_log';

    /**
     * @return list<self>
     */
    public static function fromUserRole(UserRole $userRole): array
    {
        // The default arm is the extension point for the roles a fork adds; the template ships only the two above.
        return match ($userRole) {
            UserRole::SYSTEM_ADMIN, UserRole::APP_ADMIN => self::cases(), // @phpstan-ignore match.alwaysTrue
            default => [],
        };
    }

    /**
     * Get the API guard name.
     */
    public static function getApiGuardName(): string
    {
        return 'api';
    }
}
