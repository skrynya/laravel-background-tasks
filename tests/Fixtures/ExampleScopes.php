<?php

namespace Tests\Fixtures;

use Skrynya\Laravel\BackgroundTasks\Contracts\ScheduledScopes;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;

final class ExampleScopes implements ScheduledScopes
{
    public function forTask(TaskDefinition $task): iterable
    {
        return [TaskScope::organization(101), TaskScope::organization(102)];
    }
}
