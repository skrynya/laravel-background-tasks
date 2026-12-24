<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskAction;
use Skrynya\Laravel\BackgroundTasks\Exceptions\InvalidTaskDefinitionException;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRegistry;
use Skrynya\Laravel\Permissions\Contracts\PermissionSource;
use Skrynya\Laravel\Permissions\Discovery\PermissionDiscovery;
use Skrynya\Laravel\Permissions\Jobs\SyncPermissionsJob;
use Skrynya\Laravel\Permissions\Services\PermissionSynchronizer;
use Tests\Fixtures\ExampleTask;
use Tests\Fixtures\OrgTask;
use Tests\Fixtures\PermissionTask;

it('derives action permissions without losing compatibility with existing common keys', function () {
    config(['background_tasks.tasks' => [ExampleTask::class, OrgTask::class, PermissionTask::class]]);
    $registry = app(TaskRegistry::class);
    $legacy = $registry->get('example.run', TaskScope::global());
    foreach (TaskAction::cases() as $action) {
        expect($legacy->permissionFor($action))->toBe('tasks.example');
    }

    $organization = $registry->get('org.run', TaskScope::organization(101));
    expect($organization->permissionFor(TaskAction::Run))->toBe('background-tasks.org.run.run')
        ->and($organization->permissionActions())->toBe(TaskAction::cases());

    $custom = $registry->get('permissions.sample', TaskScope::global());
    expect($custom->permissionFor(TaskAction::View))->toBe('sample.inspect')
        ->and($custom->permissionFor(TaskAction::Cancel))->toBe('sample.common')
        ->and($custom->permissionActions())->toBe([TaskAction::View, TaskAction::Cancel]);
});

it('rejects invalid action permission configuration before discovery', function () {
    $task = new #[BackgroundTask('permissions.invalid', 'Invalid permission task', permissions: ['execute' => 'foo.bar'])] class implements Task
    {
        public function rules(TaskScope $scope): array
        {
            return [];
        }

        public function execute(TaskContext $context, array $parameters): TaskResult
        {
            return new TaskResult;
        }
    };
    config(['background_tasks.tasks' => [$task::class]]);
    expect(fn () => app(TaskRegistry::class)->all())->toThrow(InvalidTaskDefinitionException::class);
});

it('does not create permissions unless the optional integration is enabled', function () {
    expect(app(PermissionDiscovery::class)->discover())->toBe([]);
    expect(app(PermissionSynchronizer::class)->sync())->toBe(0);
})->skip(fn () => ! interface_exists(PermissionSource::class), 'Optional Laravel Permissions integration is not installed.');

it('synchronizes scoped task definitions in the existing permission job without assigning grants', function () {
    config([
        'background_tasks.permissions.enabled' => true,
        'background_tasks.permissions.guard' => 'api',
        'background_tasks.tasks' => [ExampleTask::class, OrgTask::class, PermissionTask::class],
    ]);
    foreach (['permissions', 'organization_permissions'] as $name) {
        Schema::create($name, function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });
    }
    Schema::create('role_has_permissions', function (Blueprint $table): void {
        $table->unsignedBigInteger('role_id');
        $table->foreignId('permission_id')->constrained('permissions');
    });
    $id = DB::table('permissions')->insertGetId(['name' => 'tasks.example', 'guard_name' => 'api']);
    DB::table('role_has_permissions')->insert(['role_id' => 1, 'permission_id' => $id]);

    // The same job is used at onboarding and by the existing permission scheduler.
    DB::beginTransaction();
    try {
        Bus::dispatchNow(new SyncPermissionsJob(DB::connection()->getName()));
        expect(DB::table('permissions')->count())->toBe(3)
            ->and(DB::table('organization_permissions')->count())->toBe(4);
    } finally {
        DB::rollBack();
    }
    expect(DB::table('permissions')->count())->toBe(1)
        ->and(DB::table('organization_permissions')->count())->toBe(0);
    expect(app(PermissionSynchronizer::class)->sync())->toBe(6)
        ->and(app(PermissionSynchronizer::class)->sync())->toBe(0);
    expect(DB::table('permissions')->orderBy('name')->pluck('name')->all())->toBe(['sample.common', 'sample.inspect', 'tasks.example'])
        ->and(DB::table('organization_permissions')->orderBy('name')->pluck('name')->all())->toBe([
            'background-tasks.org.run.cancel',
            'background-tasks.org.run.retry',
            'background-tasks.org.run.run',
            'background-tasks.org.run.view',
        ])->and(DB::table('organization_permissions')->distinct()->pluck('guard_name')->all())->toBe(['api'])
        ->and(DB::table('role_has_permissions')->count())->toBe(1)
        ->and(DB::table('role_has_permissions')->value('permission_id'))->toBe($id);

    // Registration does not bypass the host's authorizer.
    config(['background_tasks.api.authorizer' => null]);
    $this->actingAs(actor(1))->getJson('/api/background-tasks/tasks')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/api/background-tasks/tasks/example.run/runs', ['parameters' => ['count' => 1]])->assertNotFound();
})->skip(fn () => ! interface_exists(PermissionSource::class), 'Optional Laravel Permissions integration is not installed.');
