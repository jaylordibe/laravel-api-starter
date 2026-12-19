<?php

declare(strict_types=1);

namespace App\Data;

class UserFilterData extends BaseData
{
    public function __construct(
        public ?array $roles = null,
        public ?array $permissions = null,
        ...$args
    ) {
        parent::__construct(...$args);
    }

}
