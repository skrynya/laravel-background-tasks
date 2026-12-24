<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\ScheduleType;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskTrigger;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskConflictException;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskUnavailableException;
use Skrynya\Laravel\BackgroundTasks\Jobs\RunBackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Models\TaskRun;
use Throwable;

final readonly class TaskDispatcher
{
    public function __construct(private TaskRegistry $registry, private TaskInput $input, private TaskRunStore $store) {}

    /** Trusted server entry point; HTTP callers must authorize separately. */
    public function dispatch(string $key, TaskScope $scope, #[\SensitiveParameter] array $parameters = [], ?string $actorId = null): TaskRun
    {
        $definition = $this->registry->get($key, $scope);
        if (! $definition->metadata->manual) {
            throw new TaskConflictException('Manual execution is disabled.');
        }

        return $this->enqueue($definition, $scope, $parameters, $actorId, TaskTrigger::Manual);
    }

    public function scheduled(string $key, TaskScope $scope, #[\SensitiveParameter] array $parameters = [], ?DateTimeInterface $scheduledAt = null): TaskRun
    {
        $definition = $this->registry->get($key, $scope);
        if ($definition->schedule === null) {
            throw new TaskConflictException('Task is not scheduled.');
        }

        $scheduledAt ??= now();
        if ($definition->scheduleExpression?->type() === ScheduleType::RRule && ! $definition->scheduleExpression->isDue($scheduledAt)) {
            throw new TaskConflictException('RRULE occurrence is not due.');
        }

        $minute = DateTimeImmutable::createFromInterface($scheduledAt)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i');
        $scheduleKey = hash('sha256', json_encode([$key, $scope->toArray(), $minute], JSON_THROW_ON_ERROR));

        return $this->enqueue($definition, $scope, $parameters, null, TaskTrigger::Scheduled, scheduleKey: $scheduleKey);
    }

    public function retry(TaskRun $run, ?string $actorId = null): TaskRun
    {
        $definition = $this->registry->get($run->task_key, $run->taskScope());
        if (! $definition->metadata->retryable || ! in_array($run->status, [TaskStatus::Failed, TaskStatus::Cancelled], true)) {
            throw new TaskConflictException('Retry is not available.');
        }

        return $this->enqueue($definition, $run->taskScope(), $run->parameters, $actorId, TaskTrigger::Retry, retryOf: $run->id);
    }

    private function enqueue(TaskDefinition $definition, TaskScope $scope, #[\SensitiveParameter] array $parameters, ?string $actorId, TaskTrigger $trigger, ?int $retryOf = null, ?string $scheduleKey = null): TaskRun
    {
        $metadata = $definition->metadata;
        $validated = $this->input->validate($definition, $scope, $parameters);
        $activeKey = $metadata->allowOverlap ? null : hash('sha256', json_encode([$metadata->key, $scope->toArray()], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($definition, $scope, $validated, $actorId, $trigger, $retryOf, $scheduleKey, $activeKey, $metadata): TaskRun {
                $run = TaskRun::query()->create([
                    'task_key' => $metadata->key,
                    'name' => $metadata->name,
                    'icon' => $metadata->icon,
                    'scope_type' => $scope->type,
                    'scope_id' => $scope->databaseId(),
                    'actor_id' => $actorId,
                    'trigger' => $trigger,
                    'status' => TaskStatus::Queued,
                    'retry_of_id' => $retryOf,
                    'active_key' => $activeKey,
                    'schedule_key' => $scheduleKey,
                    'parameters' => $validated,
                ]);

                DB::afterCommit(function () use ($definition, $run): void {
                    $this->send($definition, $run->id);
                });

                return $run;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($scheduleKey !== null) {
                $existing = TaskRun::query()->where('schedule_key', $scheduleKey)->first();
                if ($existing !== null) {
                    return $existing;
                }
            }
            if ($activeKey !== null && TaskRun::query()->where('active_key', $activeKey)->exists()) {
                throw new TaskConflictException('Task is already active.');
            }
            // A primary key conflict must not masquerade as an overlapping task.
            throw $exception;
        }
    }

    private function send(TaskDefinition $definition, int $runId): void
    {
        try {
            $job = new RunBackgroundTask($runId, $definition->metadata->timeout);
            $job->onConnection(config('background_tasks.queue.connection'));
            $job->onQueue($definition->metadata->queue ?? config('background_tasks.queue.name'));
            Bus::dispatch($job);
        } catch (Throwable $exception) {
            $this->store->failQueued($runId, 'dispatch_failed');
            Log::warning('Background task dispatch failed.', ['run_id' => $runId, 'exception_type' => $exception::class]);
            throw new TaskUnavailableException('Could not dispatch task.');
        }
    }
}
