<?php

namespace Skrynya\Laravel\BackgroundTasks\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskAction;

interface TaskAuthorizer
{
    public function allows(Authenticatable $user, TaskAction $action, TaskScope $scope, TaskDefinition $task): bool;
}
