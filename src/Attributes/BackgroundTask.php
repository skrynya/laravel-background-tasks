<?php

namespace Skrynya\Laravel\BackgroundTasks\Attributes;

use Attribute;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskScopeType;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class BackgroundTask
{
    /** @param array<string, string> $permissions Permission names keyed by TaskAction value. */
    public function __construct(
        public string $key,
        public string $name,
        public ?string $description = null,
        public string $icon = 'activity',
        public string $category = 'general',
        public ?string $schedule = null,
        public TaskScopeType $scope = TaskScopeType::Global,
        public ?string $permission = null,
        public bool $manual = true,
        public bool $retryable = true,
        public bool $cancellable = true,
        public bool $allowOverlap = false,
        public ?string $queue = null,
        public int $timeout = 300,
        public ?string $color = null,
        public array $permissions = [],
    ) {}
}
