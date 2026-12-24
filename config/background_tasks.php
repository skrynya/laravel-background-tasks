<?php

return [
    'table' => 'background_task_runs',
    'id_generator' => null, // class implementing shared IdGenerator, e.g. ShortflakeIdGenerator
    'tasks' => [], // Explicit allowlist of attributed Task classes.
    'queue' => ['connection' => null, 'name' => null],
    'schedule' => [
        'enabled' => false,
        'timezone' => null,
        'on_one_server' => false, // Requires a shared atomic-lock cache.
        'scopes' => null, // ScheduledScopes implementation for organization tasks.
        'overrides' => [], // task key => cron or DTSTART + RRULE, or null to disable
        'parameters' => [], // task key => trusted default parameters
        'retention_days' => null, // Opt in to automatic terminal-history pruning.
        'prune_at' => '02:30',
    ],
    'permissions' => [
        'enabled' => false, // Opt in to Laravel Permissions discovery, not automatic grants.
        'guard' => 'web',
    ],
    'api' => [
        'enabled' => false,
        'prefix' => 'api/background-tasks',
        'domain' => null,
        'middleware' => ['api', 'auth', 'throttle:60,1'],
        'authorizer' => null, // Default deny; implement TaskAuthorizer.
    ],
    'stale_after_seconds' => 3600, // Advisory heartbeat flag; does not stop workers or unlock runs.
];
