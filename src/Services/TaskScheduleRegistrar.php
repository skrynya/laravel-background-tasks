<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use DateTimeInterface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Skrynya\Laravel\BackgroundTasks\Contracts\ScheduledScopes;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\ScheduleType;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskScopeType;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskConflictException;
use Skrynya\Laravel\BackgroundTasks\Jobs\PruneTaskRuns;
use Throwable;

final readonly class TaskScheduleRegistrar
{
    public function __construct(private TaskRegistry $registry, private TaskDispatcher $dispatcher) {}

    public function register(Schedule $schedule): void
    {
        if (! config('background_tasks.schedule.enabled')) {
            return;
        }

        foreach ($this->registry->all() as $definition) {
            $task = $definition->metadata;
            if ($definition->schedule === null || ($task->scope === TaskScopeType::Organization && config('background_tasks.schedule.scopes') === null)) {
                continue;
            }

            $event = $schedule->call(fn () => $this->dispatch($definition))
                ->name('background-tasks:'.$task->key)
                ->withoutOverlapping();
            if ($definition->scheduleExpression?->type() === ScheduleType::RRule) {
                $event->everyMinute()->timezone('UTC')
                    ->when(fn () => $definition->scheduleExpression->isDue(now()));
            } else {
                $event->cron($definition->schedule);
                if ($timezone = config('background_tasks.schedule.timezone')) {
                    $event->timezone($timezone);
                }
            }
            if (config('background_tasks.schedule.on_one_server')) {
                $event->onOneServer();
            }
        }

        $days = config('background_tasks.schedule.retention_days');
        if (is_int($days) && $days > 0) {
            $event = $schedule->job(new PruneTaskRuns($days))
                ->name('background-tasks:prune-history')
                ->dailyAt(config('background_tasks.schedule.prune_at'))
                ->withoutOverlapping();
            if (config('background_tasks.schedule.on_one_server')) {
                $event->onOneServer();
            }
        }
    }

    public function dispatch(TaskDefinition $definition): void
    {
        $task = $definition->metadata;
        $parameters = config('background_tasks.schedule.parameters', [])[$task->key] ?? [];
        $scheduledAt = now();
        if ($definition->scheduleExpression?->type() === ScheduleType::RRule && ! $definition->scheduleExpression->isDue($scheduledAt)) {
            return;
        }

        try {
            $scopes = $this->scopes($definition);
            foreach ($scopes as $scope) {
                $this->dispatchScope($definition, $scope, $parameters, $scheduledAt);
            }
        } catch (Throwable $exception) {
            Log::warning('Scheduled background tasks could not resolve scopes.', ['task_key' => $task->key, 'exception_type' => $exception::class]);
        }
    }

    private function dispatchScope(TaskDefinition $definition, mixed $scope, mixed $parameters, DateTimeInterface $scheduledAt): void
    {
        $task = $definition->metadata;

        try {
            if (! $scope instanceof TaskScope || $scope->type !== $task->scope || ! is_array($parameters)) {
                throw new \LogicException('Invalid scheduled task scope.');
            }
            $this->dispatcher->scheduled($task->key, $scope, $parameters, $scheduledAt);
        } catch (TaskConflictException) {
            // An exclusive task is already running; a later schedule can try again.
        } catch (Throwable $exception) {
            Log::warning('Scheduled background task could not be dispatched.', ['task_key' => $task->key, 'exception_type' => $exception::class]);
        }
    }

    private function scopes(TaskDefinition $definition): iterable
    {
        if ($definition->metadata->scope === TaskScopeType::Global) {
            return [TaskScope::global()];
        }

        $provider = config('background_tasks.schedule.scopes');
        if ($provider === null) {
            return [];
        }

        $instance = app($provider);
        if (! $instance instanceof ScheduledScopes) {
            throw new \LogicException('Invalid scheduled scopes provider.');
        }

        return $instance->forTask($definition);
    }
}
