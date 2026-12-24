<?php

namespace Tests\Fixtures;

use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;

#[BackgroundTask('calendar.run', 'Calendar task', schedule: "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;COUNT=1")]
final class RRuleTask implements Task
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
