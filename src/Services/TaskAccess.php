<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Skrynya\Laravel\BackgroundTasks\Contracts\TaskAuthorizer;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskAction;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskNotFoundException;

final class TaskAccess
{
    public function allows(Authenticatable $user, TaskAction $action, TaskScope $scope, TaskDefinition $definition): bool
    {
        $authorizer = config('background_tasks.api.authorizer');
        if (! is_string($authorizer) || $definition->metadata->scope !== $scope->type) {
            return false;
        }

        $instance = app($authorizer);

        return $instance instanceof TaskAuthorizer && $instance->allows($user, $action, $scope, $definition);
    }

    public function require(Authenticatable $user, TaskAction $action, TaskScope $scope, TaskDefinition $definition): void
    {
        if (! $this->allows($user, $action, $scope, $definition)) {
            throw new TaskNotFoundException('Task not found.');
        }
    }
}
