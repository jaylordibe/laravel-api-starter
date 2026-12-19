<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum AppPlatform: string
{
    use EnumTrait;

    case DESKTOP = 'desktop';
    case MOBILE = 'mobile';
    case WEB = 'web';

}
