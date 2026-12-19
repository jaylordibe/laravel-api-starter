<?php

declare(strict_types=1);

use Imtigger\LaravelJobStatus\EventManagers\DefaultEventManager;
use Imtigger\LaravelJobStatus\JobStatus;

return [
    'model' => JobStatus::class,
    'event_manager' => DefaultEventManager::class,
    'database_connection' => null,
];
