<?php

namespace Skrynya\Laravel\BackgroundTasks\Contracts;

use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;

interface Task
{
    /** @return array<string, mixed> Laravel validation rules for accepted parameters. */
    public function rules(TaskScope $scope): array;

    /** @param array<string, mixed> $parameters Validated input; check cancellation at safe points. */
    public function execute(TaskContext $context, array $parameters): TaskResult;
}
