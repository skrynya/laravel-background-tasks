<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use InvalidArgumentException;
use ReflectionClass;
use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskAction;
use Skrynya\Laravel\BackgroundTasks\Exceptions\InvalidTaskDefinitionException;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskNotFoundException;
use Skrynya\Laravel\BackgroundTasks\Schedules\ScheduleParser;

final class TaskRegistry
{
    /** @var array<string, TaskDefinition>|null */
    private ?array $definitions = null;

    /** @return array<string, TaskDefinition> */
    public function all(): array
    {
        if ($this->definitions !== null) {
            return $this->definitions;
        }

        $classes = config('background_tasks.tasks', []);
        if (! is_array($classes) || ! array_is_list($classes)) {
            throw new InvalidTaskDefinitionException('Task classes must be a list.');
        }

        $overrides = config('background_tasks.schedule.overrides', []);
        if (! is_array($overrides)) {
            throw new InvalidTaskDefinitionException('Schedule overrides must be a keyed array.');
        }

        $definitions = [];
        foreach ($classes as $class) {
            if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Task::class)) {
                throw new InvalidTaskDefinitionException('Registered class must implement Task.');
            }

            $reflection = new ReflectionClass($class);
            $attributes = $reflection->getAttributes(BackgroundTask::class);
            if ($reflection->isAbstract() || count($attributes) !== 1) {
                throw new InvalidTaskDefinitionException('A concrete task requires one BackgroundTask attribute.');
            }

            $metadata = $attributes[0]->newInstance();
            $this->validate($metadata);
            if (isset($definitions[$metadata->key])) {
                throw new InvalidTaskDefinitionException('Duplicate background task key: '.$metadata->key);
            }
            $expression = array_key_exists($metadata->key, $overrides) ? $overrides[$metadata->key] : $metadata->schedule;
            if ($expression !== null && ! is_string($expression)) {
                throw new InvalidTaskDefinitionException('Invalid schedule override: '.$metadata->key);
            }
            try {
                $definitions[$metadata->key] = new TaskDefinition($class, $metadata, $expression);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidTaskDefinitionException('Invalid schedule: '.$metadata->key.'. '.$exception->getMessage(), previous: $exception);
            }
        }

        if (array_diff_key($overrides, $definitions) !== []) {
            throw new InvalidTaskDefinitionException('Schedule override refers to an unknown task.');
        }

        return $this->definitions = $definitions;
    }

    public function get(string $key, TaskScope $scope): TaskDefinition
    {
        $definition = $this->all()[$key] ?? null;
        if ($definition === null || $definition->metadata->scope !== $scope->type) {
            throw new TaskNotFoundException('Task not found.');
        }

        return $definition;
    }

    private function validate(BackgroundTask $task): void
    {
        if (preg_match('/^[a-z][a-z0-9._-]{0,119}$/D', $task->key) !== 1
            || trim($task->name) === '' || mb_strlen($task->name) > 255
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9:_-]{0,119}$/D', $task->icon) !== 1
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,119}$/D', $task->category) !== 1
            || $task->timeout < 1 || $task->timeout > 86400
            || ($task->color !== null && preg_match('/^#[0-9a-fA-F]{6}$/D', $task->color) !== 1)
            || ($task->queue !== null && trim($task->queue) === '')) {
            throw new InvalidTaskDefinitionException('Invalid background task metadata: '.$task->key);
        }
        if ($task->permission !== null && ! self::validPermission($task->permission)) {
            throw new InvalidTaskDefinitionException('Invalid common permission: '.$task->key);
        }
        foreach ($task->permissions as $action => $permission) {
            if (! is_string($action) || TaskAction::tryFrom($action) === null || ! self::validPermission($permission)) {
                throw new InvalidTaskDefinitionException('Invalid task action permission: '.$task->key);
            }
        }
        try {
            ScheduleParser::parse($task->schedule);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidTaskDefinitionException('Invalid schedule: '.$task->key.'. '.$exception->getMessage(), previous: $exception);
        }
    }

    private static function validPermission(mixed $permission): bool
    {
        return is_string($permission) && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,254}\z/', $permission) === 1;
    }
}
