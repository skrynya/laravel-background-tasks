<?php

namespace Skrynya\Laravel\BackgroundTasks\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRunner;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRunStore;
use Throwable;

final class RunBackgroundTask implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $runId, public int $timeout) {}

    public function handle(TaskRunner $runner): void
    {
        $runner->run($this->runId);
    }

    public function failed(?Throwable $exception): void
    {
        app(TaskRunStore::class)->failQueued($this->runId, 'worker_failed');
    }
}
