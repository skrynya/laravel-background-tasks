<?php

namespace Tests\Fixtures;

use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Models\TaskRun;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRunStore;

#[BackgroundTask('cancel.run', 'Cooperative task')]
final class CancelTask implements Task
{
    public function rules(TaskScope $scope): array
    {
        return [];
    }

    public function execute(TaskContext $context, array $parameters): TaskResult
    {
        $context->progress(1, 2);
        app(TaskRunStore::class)->requestCancellation(TaskRun::query()->findOrFail($context->runId));
        $context->checkpoint();

        return new TaskResult(['should_not_complete' => true]);
    }
}
