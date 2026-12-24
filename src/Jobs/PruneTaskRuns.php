<?php

namespace Skrynya\Laravel\BackgroundTasks\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRunStore;

final class PruneTaskRuns implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $days) {}

    public function handle(TaskRunStore $store): void
    {
        $store->prune($this->days);
    }
}
