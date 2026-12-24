<?php

namespace Skrynya\Laravel\BackgroundTasks\Contracts;

use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;

interface ScheduledScopes
{
    /** @return iterable<TaskScope> Trusted scopes; called at execution time, never during app boot. */
    public function forTask(TaskDefinition $task): iterable;
}
