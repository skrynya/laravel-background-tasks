<?php

namespace Tests\Fixtures;

use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;

#[BackgroundTask('permissions.sample', 'Permission task', permission: 'sample.common', manual: false, retryable: false, permissions: ['view' => 'sample.inspect'])]
final class PermissionTask implements Task
{
    public function rules(TaskScope $scope): array
    {
        return [];
    }

    public function execute(TaskContext $context, array $parameters): TaskResult
    {
        return new TaskResult;
    }
}
