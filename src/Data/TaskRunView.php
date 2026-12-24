<?php

namespace Skrynya\Laravel\BackgroundTasks\Data;

use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;
use Skrynya\Laravel\BackgroundTasks\Models\TaskRun;

final class TaskRunView
{
    public static function make(TaskRun $run): array
    {
        $total = $run->progress_total;
        $percent = $run->status === TaskStatus::Completed ? 100 : ($total > 0 ? min(100, (int) round(100 * $run->progress_current / $total)) : null);
        $staleAfter = max(1, (int) config('background_tasks.stale_after_seconds', 3600));
        $lastHeartbeat = $run->heartbeat_at ?? $run->created_at;

        return [
            'id' => $run->id,
            'key' => $run->task_key,
            'name' => __($run->name),
            'icon' => $run->icon,
            'scope' => $run->taskScope()->toArray(),
            'trigger' => $run->trigger->value,
            'status' => $run->status->value,
            'retry_of_id' => $run->retry_of_id,
            'actor_id' => $run->actor_id,
            'progress_current' => $run->progress_current,
            'progress_total' => $total,
            'progress_percent' => $percent,
            'message' => $run->message,
            'result' => $run->result,
            'error_code' => $run->error_code,
            'error_message' => $run->error_code === null ? null : __('background-tasks::messages.'.$run->error_code),
            'created_at' => $run->created_at?->toISOString(),
            'started_at' => $run->started_at?->toISOString(),
            'finished_at' => $run->finished_at?->toISOString(),
            'heartbeat_at' => $run->heartbeat_at?->toISOString(),
            'duration_ms' => $run->duration_ms,
            'cancel_requested' => $run->cancel_requested_at !== null,
            'stale' => ! $run->status->terminal() && $lastHeartbeat !== null && $lastHeartbeat->lt(now()->subSeconds($staleAfter)),
        ];
    }
}
