<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use Illuminate\Support\Facades\Log;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;
use Skrynya\Laravel\BackgroundTasks\Events\TaskFinished;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskConflictException;
use Skrynya\Laravel\BackgroundTasks\Models\TaskRun;
use Throwable;

final class TaskRunStore
{
    public function claim(int $id): ?TaskRun
    {
        $now = now();
        $changed = TaskRun::query()->whereKey($id)
            ->where('status', TaskStatus::Queued->value)
            ->update([
                'status' => TaskStatus::Running->value,
                'started_at' => $now->format(TaskRun::DATABASE_DATE_FORMAT),
                'heartbeat_at' => $now->format(TaskRun::DATABASE_DATE_FORMAT),
            ]);

        return $changed === 1 ? TaskRun::query()->find($id) : null;
    }

    public function complete(int $id, TaskResult $result): void
    {
        $this->finish($id, TaskStatus::Completed, [
            'result' => json_encode($result->data, JSON_THROW_ON_ERROR),
            'extra->message' => $result->message,
        ], [TaskStatus::Running]);
    }

    public function fail(int $id, string $code = 'task_failed'): void
    {
        $this->finish($id, TaskStatus::Failed, ['error_code' => $code], [TaskStatus::Queued, TaskStatus::Running]);
    }

    /** A queue failure before a claim is safe to terminate. A running worker may still be alive. */
    public function failQueued(int $id, string $code = 'worker_failed'): void
    {
        $this->finish($id, TaskStatus::Failed, ['error_code' => $code], [TaskStatus::Queued]);
    }

    /**
     * Trusted operator/service entry point only: call after independently confirming
     * the old worker is stopped. Age alone is not evidence that execution stopped.
     */
    public function confirmAbandoned(int $id): bool
    {
        $run = TaskRun::query()->find($id);
        $cutoff = now()->subSeconds(max(1, (int) config('background_tasks.stale_after_seconds', 3600)));
        if ($run === null || $run->status !== TaskStatus::Running || $run->heartbeat_at === null || ! $run->heartbeat_at->lt($cutoff)) {
            return false;
        }

        return $this->finish($id, TaskStatus::Failed, ['error_code' => 'worker_abandoned'], [TaskStatus::Running], $cutoff);
    }

    public function cancelled(int $id): void
    {
        $this->finish($id, TaskStatus::Cancelled, [], [TaskStatus::Running]);
    }

    public function requestCancellation(TaskRun $run): TaskRun
    {
        // Queued tasks can be atomically cancelled before any worker claims them.
        if ($this->finish($run->id, TaskStatus::Cancelled, ['cancel_requested_at' => now()->format(TaskRun::DATABASE_DATE_FORMAT)], [TaskStatus::Queued])) {
            return $run->refresh();
        }

        $updated = TaskRun::query()->whereKey($run->id)
            ->where('status', TaskStatus::Running->value)
            ->whereNull('cancel_requested_at')
            ->update(['cancel_requested_at' => now()->format(TaskRun::DATABASE_DATE_FORMAT)]);

        $run->refresh();
        if ($updated !== 1 && ! ($run->status === TaskStatus::Running && $run->cancel_requested_at !== null)) {
            throw new TaskConflictException('Task is no longer active.');
        }

        return $run;
    }

    /** @param list<TaskStatus> $allowed */
    private function finish(int $id, TaskStatus $status, array $changes, array $allowed, ?\DateTimeInterface $heartbeatCutoff = null): bool
    {
        $run = TaskRun::query()->find($id);
        if ($run === null || ! in_array($run->status, $allowed, true)) {
            return false;
        }

        $now = now();
        $fields = [
            'status' => $status->value,
            'active_key' => null,
            'finished_at' => $now->format(TaskRun::DATABASE_DATE_FORMAT),
            'duration_ms' => $run->started_at === null ? null : max(0, (int) $run->started_at->diffInMilliseconds($now)),
            ...$changes,
        ];
        if ($status === TaskStatus::Completed && $run->progress_total !== null) {
            $fields['progress_current'] = $run->progress_total;
        }

        $query = TaskRun::query()->whereKey($id)->where('status', $run->status->value);
        if ($heartbeatCutoff !== null) {
            $query->where('heartbeat_at', '<', $heartbeatCutoff->format(TaskRun::DATABASE_DATE_FORMAT));
        }
        $changed = $query->update($fields);
        if ($changed !== 1) {
            return false;
        }

        try {
            event(new TaskFinished($id, $status));
        } catch (Throwable $exception) {
            Log::warning('Background task completion listener failed.', ['run_id' => $id, 'exception_type' => $exception::class]);
        }

        return true;
    }

    public function prune(int $days): int
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('Retention must be at least one day.');
        }

        return TaskRun::query()
            ->whereIn('status', [TaskStatus::Completed->value, TaskStatus::Failed->value, TaskStatus::Cancelled->value])
            ->where('finished_at', '<', now()->subDays($days)->format(TaskRun::DATABASE_DATE_FORMAT))
            ->delete();
    }
}
