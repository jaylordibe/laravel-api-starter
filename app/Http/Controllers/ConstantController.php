<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ActivityLogType;
use App\Enums\AppPlatform;
use App\Enums\DeviceOs;
use App\Enums\DeviceType;
use App\Enums\SpreadsheetReaderType;
use App\Enums\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

class ConstantController extends Controller
{
    /**
     * Get activity log types.
     */
    public function getActivityLogTypes(): JsonResponse
    {
        return response()->json(ActivityLogType::cases());
    }

    /**
     * Get app platforms.
     */
    public function getAppPlatforms(): JsonResponse
    {
        return response()->json(AppPlatform::cases());
    }

    /**
     * Get device OS.
     */
    public function getDeviceOs(): JsonResponse
    {
        return response()->json(DeviceOs::cases());
    }

    /**
     * Get device types.
     */
    public function getDeviceTypes(): JsonResponse
    {
        return response()->json(DeviceType::cases());
    }

    /**
     * Get spreadsheet reader types.
     */
    public function getSpreadsheetReaderTypes(): JsonResponse
    {
        return response()->json(SpreadsheetReaderType::cases());
    }

    /**
     * Get user roles.
     */
    public function getUserRoles(): JsonResponse
    {
        return response()->json(UserRole::cases());
    }
}
