<?php

namespace Skrynya\Laravel\BackgroundTasks\Integrations\Permissions;

use Skrynya\Laravel\BackgroundTasks\Exceptions\InvalidTaskDefinitionException;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRegistry;
use Skrynya\Laravel\Permissions\Attributes\Permission;
use Skrynya\Laravel\Permissions\Contracts\PermissionSource;
use Skrynya\Laravel\Permissions\Enums\PermissionScope;

final readonly class BackgroundTaskPermissionSource implements PermissionSource
{
    public function __construct(private TaskRegistry $registry) {}

    public function permissions(): iterable
    {
        if (! config('background_tasks.permissions.enabled')) {
            return;
        }

        $guard = config('background_tasks.permissions.guard', 'web');
        if (! is_string($guard)) {
            throw new InvalidTaskDefinitionException('Invalid background task permission guard.');
        }

        foreach ($this->registry->all() as $definition) {
            foreach ($definition->permissionActions() as $action) {
                yield new Permission($definition->permissionFor($action), PermissionScope::from($definition->metadata->scope->value), $guard);
            }
        }
    }
}
