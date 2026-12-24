<?php

namespace Skrynya\Laravel\BackgroundTasks\Events;

use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;

final readonly class TaskFinished
{
    public function __construct(public int $runId, public TaskStatus $status) {}
}
