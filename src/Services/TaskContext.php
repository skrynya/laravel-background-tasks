<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use InvalidArgumentException;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskCancelledException;
use Skrynya\Laravel\BackgroundTasks\Models\TaskRun;

final readonly class TaskContext
{
    public function __construct(public int $runId, public TaskScope $scope) {}

    /** Call before irreversible work and between bounded units. */
    public function checkpoint(): void
    {
        $run = TaskRun::query()->find($this->runId);
        if ($run === null || $run->status !== TaskStatus::Running || $run->cancel_requested_at !== null) {
            throw new TaskCancelledException('Task cancellation acknowledged.');
        }
    }

    /** Message is explicitly public; never include credentials, raw exceptions or sensitive records. */
    public function progress(int $current, ?int $total = null, ?string $message = null): void
    {
        if ($current < 0 || ($total !== null && ($total < 0 || $current > $total))) {
            throw new InvalidArgumentException('Invalid task progress.');
        }
        $this->checkpoint();

        $updated = TaskRun::query()->whereKey($this->runId)
            ->where('status', TaskStatus::Running->value)->whereNull('cancel_requested_at')
            ->update([
                'progress_current' => $current,
                'progress_total' => $total,
                'extra->message' => $message,
                'heartbeat_at' => now()->format(TaskRun::DATABASE_DATE_FORMAT),
            ]);

        if ($updated !== 1) {
            $this->checkpoint();
        }
    }

    public function heartbeat(): void
    {
        $this->checkpoint();
        TaskRun::query()->whereKey($this->runId)
            ->where('status', TaskStatus::Running->value)->whereNull('cancel_requested_at')
            ->update(['heartbeat_at' => now()->format(TaskRun::DATABASE_DATE_FORMAT)]);
    }
}
