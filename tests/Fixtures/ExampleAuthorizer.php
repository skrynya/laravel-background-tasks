<?php

namespace Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Skrynya\Laravel\BackgroundTasks\Contracts\TaskAuthorizer;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskAction;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskScopeType;

final class ExampleAuthorizer implements TaskAuthorizer
{
    public function allows(Authenticatable $user, TaskAction $action, TaskScope $scope, TaskDefinition $task): bool
    {
        $id = (int) $user->getAuthIdentifier();
        if ($scope->type === TaskScopeType::Organization && $scope->id !== '101') {
            return false;
        }

        return $id === 1 || ($id === 2 && $action === TaskAction::View);
    }
}
