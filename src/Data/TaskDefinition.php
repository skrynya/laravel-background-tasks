<?php

namespace Skrynya\Laravel\BackgroundTasks\Data;

use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\ScheduleExpression;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskAction;
use Skrynya\Laravel\BackgroundTasks\Schedules\ScheduleParser;

final readonly class TaskDefinition
{
    public ?ScheduleExpression $scheduleExpression;

    /** @param class-string<Task> $class */
    public function __construct(public string $class, public BackgroundTask $metadata, public ?string $schedule)
    {
        $this->scheduleExpression = ScheduleParser::parse($schedule);
    }

    /** Explicit action key, then common legacy key, then a deterministic default. */
    public function permissionFor(TaskAction $action): string
    {
        return $this->metadata->permissions[$action->value]
            ?? $this->metadata->permission
            ?? "background-tasks.{$this->metadata->key}.{$action->value}";
    }

    /** @return list<TaskAction> */
    public function permissionActions(): array
    {
        $actions = [TaskAction::View];
        if ($this->metadata->manual || $this->metadata->retryable) {
            $actions[] = TaskAction::Run;
        }
        if ($this->metadata->retryable) {
            $actions[] = TaskAction::Retry;
        }
        if ($this->metadata->cancellable) {
            $actions[] = TaskAction::Cancel;
        }

        return $actions;
    }

    public function description(): array
    {
        $task = $this->metadata;

        return [
            'key' => $task->key,
            'name' => __($task->name),
            'description' => $task->description === null ? null : __($task->description),
            'icon' => $task->icon,
            'color' => $task->color,
            'category' => $task->category,
            'schedule' => $this->schedule,
            'schedule_type' => $this->scheduleExpression?->type()->value,
            'scope' => $task->scope->value,
            'manual' => $task->manual,
            'retryable' => $task->retryable,
            'cancellable' => $task->cancellable,
        ];
    }
}
