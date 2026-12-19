<?php

declare(strict_types=1);

namespace App\Enums;

use App\Traits\EnumTrait;

enum Gender: string
{
    use EnumTrait;

    case MALE = 'male';
    case FEMALE = 'female';

}
