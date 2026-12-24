<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskTrigger;
use Skrynya\Laravel\BackgroundTasks\Events\TaskFinished;
use Skrynya\Laravel\BackgroundTasks\Exceptions\InvalidTaskDefinitionException;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskCancelledException;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskConflictException;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskNotFoundException;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskUnavailableException;
use Skrynya\Laravel\BackgroundTasks\Jobs\RunBackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Models\TaskRun;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;
use Skrynya\Laravel\BackgroundTasks\Services\TaskDirectory;
use Skrynya\Laravel\BackgroundTasks\Services\TaskDispatcher;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRegistry;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRunner;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRunStore;
use Skrynya\Laravel\BackgroundTasks\Services\TaskScheduleRegistrar;
use Tests\Fixtures\ExampleIdGenerator;
use Tests\Fixtures\ExampleScopes;
use Tests\Fixtures\ExampleTask;

function dispatchExample(array $parameters = ['count' => 2]): TaskRun
{
    return app(TaskDispatcher::class)->dispatch('example.run', TaskScope::global(), $parameters);
}

function actor(int $id): GenericUser
{
    return new GenericUser(['id' => $id, 'email' => 'actor@example.test']);
}

it('registers typed task definitions and rejects invalid registrations and scope mismatch', function () {
    $registry = app(TaskRegistry::class);
    expect($registry->all())->toHaveCount(3)
        ->and($registry->get('example.run', TaskScope::global())->metadata->icon)->toBe('database');
    expect(fn () => $registry->get('example.run', TaskScope::organization(101)))->toThrow(TaskNotFoundException::class);
    config(['background_tasks.tasks' => [ExampleTask::class, ExampleTask::class]]);
    expect(fn () => (new TaskRegistry)->all())->toThrow(InvalidTaskDefinitionException::class);
});

it('retains the exact mass assignment allowlist using Laravel Fillable attributes', function () {
    $model = new TaskRun;
    expect($model->getFillable())->toBe([
        'task_key', 'name', 'icon', 'scope_type', 'scope_id', 'actor_id',
        'trigger', 'status', 'active_key', 'schedule_key', 'retry_of_id',
        'parameters', 'result', 'message', 'error_code', 'progress_current',
        'progress_total', 'heartbeat_at', 'started_at', 'cancel_requested_at',
        'finished_at', 'duration_ms', 'created_at', 'updated_at',
    ])->and($model->isFillable('id'))->toBeFalse()->and($model->isFillable('extra'))->toBeFalse();
    $model->fill(['name' => 'Display name', 'icon' => 'tag', 'message' => 'Example']);
    expect($model->name)->toBe('Display name')
        ->and($model->getExtraKey('icon'))->toBe('tag')
        ->and($model->getExtraKey('message'))->toBe('Example');
});

it('dispatches only a run identifier and stores validated parameters encrypted', function () {
    Bus::fake();
    $run = dispatchExample(['count' => 2, 'secret' => 'private-input']);
    expect($run->status)->toBe(TaskStatus::Queued)
        ->and($run->parameters)->toBe(['count' => 2, 'secret' => 'private-input']);
    $raw = DB::table($run->getTable())->where('id', $run->id)->value('parameters');
    expect($raw)->not->toContain('private-input');
    expect($run->toArray())->not->toHaveKey('parameters');
    Bus::assertDispatched(RunBackgroundTask::class, fn ($job) => $job->runId === $run->id && ! str_contains(serialize($job), 'private-input'));
});

it('stores run display metadata in JSON extra and retains the public API shape', function () {
    Bus::fake();
    $run = dispatchExample()->refresh();
    $columns = Schema::getColumnListing($run->getTable());
    expect($columns)->toContain('extra', 'parameters', 'result', 'status', 'progress_current')
        ->not->toContain('name', 'icon', 'message');
    $raw = DB::table($run->getTable())->where('id', $run->id)->value('extra');
    expect(json_decode($raw, true, flags: JSON_THROW_ON_ERROR))->toBe([
        'name' => 'Example task',
        'icon' => 'database',
    ]);
    expect($run->name)->toBe('Example task')
        ->and($run->icon)->toBe('database')
        ->and($run->message)->toBeNull()
        ->and($run->toArray()['name'])->toBe('Example task');
    $this->actingAs(actor(1))->getJson('/api/background-tasks/runs/'.$run->id)
        ->assertOk()->assertJsonPath('name', 'Example task')->assertJsonPath('icon', 'database')
        ->assertJsonPath('message', null)->assertJsonMissingPath('extra')->assertJsonMissingPath('parameters');
});

it('atomically changes only the extra message while retaining metadata through progress and completion', function () {
    Bus::fake();
    $run = dispatchExample();
    $store = app(TaskRunStore::class);
    $store->claim($run->id);
    $context = new TaskContext($run->id, TaskScope::global());

    $run->refresh()->setExtraKey('custom', ['value' => 42])->save();
    $context->progress(1, 3, 'Перший крок');
    expect($run->fresh()->message)->toBe('Перший крок')
        ->and($run->fresh()->getExtraKey('custom.value'))->toBe(42)
        ->and($run->fresh()->progress_current)->toBe(1);

    $context->progress(2, 3);
    expect($run->fresh()->message)->toBeNull()
        ->and($run->fresh()->name)->toBe('Example task')
        ->and($run->fresh()->icon)->toBe('database');

    $context->progress(3, 3, 'Finishing');
    $store->complete($run->id, new TaskResult(['processed' => 3], 'Done'));
    $run->refresh();
    expect($run->status)->toBe(TaskStatus::Completed)
        ->and($run->result)->toBe(['processed' => 3])
        ->and($run->message)->toBe('Done')
        ->and($run->getExtraKey('custom.value'))->toBe(42)
        ->and($run->name)->toBe('Example task')
        ->and($run->icon)->toBe('database');
    expect(fn () => $context->progress(1, 3, 'Late'))->toThrow(TaskCancelledException::class);
    $store->complete($run->id, new TaskResult([], 'Late completion'));
    expect($run->fresh()->message)->toBe('Done')
        ->and($run->fresh()->progress_current)->toBe(3);
});

it('clears an earlier progress message when the final result has no message', function () {
    Bus::fake();
    $run = dispatchExample();
    $store = app(TaskRunStore::class);
    $store->claim($run->id);
    (new TaskContext($run->id, TaskScope::global()))->progress(1, 1, 'Working');
    $store->complete($run->id, new TaskResult);
    expect($run->fresh()->message)->toBeNull()
        ->and($run->fresh()->name)->toBe('Example task')
        ->and($run->fresh()->icon)->toBe('database');
});

it('rejects unknown and invalid parameters before dispatching', function () {
    Bus::fake();
    expect(fn () => dispatchExample(['count' => 0]))->toThrow(ValidationException::class);
    expect(fn () => dispatchExample(['count' => 2, 'evil' => true]))->toThrow(ValidationException::class);
    expect(TaskRun::count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('atomically claims a run once, tracks progress, releases exclusivity and emits completion', function () {
    Bus::fake();
    Event::fake([TaskFinished::class]);
    $run = dispatchExample();
    expect(fn () => dispatchExample())->toThrow(TaskConflictException::class);
    app(TaskRunner::class)->run($run->id);
    app(TaskRunner::class)->run($run->id);
    $run->refresh();
    expect($run->status)->toBe(TaskStatus::Completed)
        ->and($run->progress_current)->toBe(2)
        ->and($run->result)->toBe(['processed' => 2])
        ->and($run->active_key)->toBeNull()
        ->and($run->duration_ms)->toBeInt();
    Event::assertDispatchedTimes(TaskFinished::class, 1);
    expect(dispatchExample()->id)->not->toBe($run->id);
});

it('keeps failed history and creates a separate retry without exposing exceptions', function () {
    Bus::fake();
    $run = dispatchExample(['count' => 2, 'secret' => 'private-input', 'fail' => true]);
    app(TaskRunner::class)->run($run->id);
    $run->refresh();
    expect($run->status)->toBe(TaskStatus::Failed)
        ->and($run->error_code)->toBe('task_failed')
        ->and(json_encode($run->toArray()))->not->toContain('private-input');
    $retry = app(TaskDispatcher::class)->retry($run, '1');
    expect($retry->retry_of_id)->toBe($run->id)
        ->and($retry->trigger)->toBe(TaskTrigger::Retry)
        ->and($run->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($retry->parameters)->toBe($run->parameters);
});

it('cancels a queued run without executing it and acknowledges cooperative cancellation', function () {
    Bus::fake();
    $run = dispatchExample();
    $cancelled = app(TaskRunStore::class)->requestCancellation($run);
    app(TaskRunner::class)->run($run->id);
    expect($cancelled->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($cancelled->fresh()->started_at)->toBeNull()
        ->and($cancelled->fresh()->active_key)->toBeNull();
    $running = app(TaskDispatcher::class)->dispatch('cancel.run', TaskScope::global());
    app(TaskRunner::class)->run($running->id);
    expect($running->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($running->fresh()->result)->toBeNull();
});

it('deduplicates scheduled launches per minute and allows independent organizations', function () {
    Bus::fake();
    $dispatcher = app(TaskDispatcher::class);
    $one = $dispatcher->scheduled('org.run', TaskScope::organization(101));
    $duplicate = $dispatcher->scheduled('org.run', TaskScope::organization(101));
    $two = $dispatcher->scheduled('org.run', TaskScope::organization(102));
    expect($one->id)->toBe($duplicate->id)
        ->and($two->id)->not->toBe($one->id)
        ->and($one->trigger)->toBe(TaskTrigger::Scheduled);
    Bus::assertDispatchedTimes(RunBackgroundTask::class, 2);
});

it('dispatches after a committed transaction and never queues rolled back records', function () {
    Bus::fake();
    DB::beginTransaction();
    try {
        dispatchExample();
        Bus::assertNothingDispatched();
    } finally {
        DB::rollBack();
    }
    expect(TaskRun::count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('runs through the real synchronous queue driver and returns public result', function () {
    $run = dispatchExample();
    expect($run->fresh()->status)->toBe(TaskStatus::Completed)
        ->and($run->fresh()->result)->toBe(['processed' => 2]);
});

it('prunes only terminal old records and never releases active runs by age', function () {
    $done = dispatchExample();
    Bus::fake();
    $active = dispatchExample();
    $done->update(['finished_at' => now()->subDays(45)]);
    $active->update(['created_at' => now()->subDays(45)]);
    expect(app(TaskRunStore::class)->prune(30))->toBe(1)
        ->and($active->fresh()->status)->toBe(TaskStatus::Queued)
        ->and($done->fresh())->toBeNull();
});

it('supports a configured shared non-incrementing ID generator', function () {
    $migration = require __DIR__.'/../../database/migrations/2026_12_23_000001_create_background_task_runs_table.php';
    $migration->down();
    config(['background_tasks.id_generator' => ExampleIdGenerator::class]);
    app()->singleton(ExampleIdGenerator::class);
    $migration->up();
    Bus::fake();
    $run = dispatchExample();
    expect($run->getIncrementing())->toBeFalse()->and($run->id)->toBe(900000000000001);
});

it('registers cron events and dispatches only explicitly provided organization scopes', function () {
    Bus::fake();
    config(['background_tasks.schedule.enabled' => true, 'background_tasks.schedule.scopes' => ExampleScopes::class, 'background_tasks.schedule.parameters' => ['example.run' => ['count' => 1]]]);
    $schedule = new Schedule;
    $registrar = app(TaskScheduleRegistrar::class);
    $registrar->register($schedule);
    expect(collect($schedule->events())->pluck('expression')->all())->toContain('0 2 * * *', '*/15 * * * *');
    $registrar->dispatch(app(TaskRegistry::class)->get('org.run', TaskScope::organization(101)));
    expect(TaskRun::query()->pluck('scope_id')->sort()->values()->all())->toBe(['101', '102']);
});

it('requires authentication and denies the API by default without an authorizer', function () {
    $this->getJson('/api/background-tasks/tasks')->assertUnauthorized();
    config(['background_tasks.api.authorizer' => null]);
    $this->actingAs(actor(1))->getJson('/api/background-tasks/tasks')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/api/background-tasks/tasks/example.run/runs', ['parameters' => ['count' => 1]])->assertNotFound();
});

it('offers only authorized forms and separates view permission from dispatch', function () {
    $this->actingAs(actor(2))->getJson('/api/background-tasks/tasks')->assertOk()
        ->assertJsonPath('data.0.key', 'example.run')->assertJsonPath('data.0.can_run', false)->assertJsonPath('data.0.form', null);
    $this->postJson('/api/background-tasks/tasks/example.run/runs', ['parameters' => ['count' => 1]])->assertNotFound();
    $this->actingAs(actor(1))->getJson('/api/background-tasks/tasks')->assertOk()
        ->assertJsonPath('data.0.form.fields.0.key', 'count')->assertJsonPath('data.0.form.fields.1.component', 'password');
});

it('serves task history and public results without input or raw exception leakage', function () {
    $this->actingAs(actor(1));
    $result = $this->postJson('/api/background-tasks/tasks/example.run/runs', ['parameters' => ['count' => 2, 'secret' => 'private-input']])
        ->assertAccepted()->assertJsonPath('status', 'completed')->assertJsonPath('result.processed', 2)->assertJsonMissingPath('parameters');
    $id = $result->json('id');
    $this->getJson('/api/background-tasks/runs/'.$id)->assertOk()->assertJsonMissingPath('parameters')->assertDontSee('private-input');
    $this->getJson('/api/background-tasks/runs?status=completed')->assertOk()->assertJsonCount(1, 'data');
    $this->postJson('/api/background-tasks/tasks/example.run/runs', ['parameters' => ['count' => 1, 'secret' => 'private-input', 'fail' => true]])
        ->assertAccepted()->assertJsonPath('error_code', 'task_failed')->assertDontSee('private-input');
});

it('hides other organization runs and rejects cross-scope mutation', function () {
    $dispatcher = app(TaskDispatcher::class);
    $allowed = $dispatcher->dispatch('org.run', TaskScope::organization(101));
    $foreign = $dispatcher->dispatch('org.run', TaskScope::organization(102));
    $this->actingAs(actor(1));
    $this->getJson('/api/background-tasks/runs?scope=organization&scope_id=101')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $allowed->id);
    $this->getJson('/api/background-tasks/runs/'.$foreign->id.'?scope=organization&scope_id=102')->assertNotFound();
    $this->postJson('/api/background-tasks/runs/'.$foreign->id.'/cancel', ['scope' => 'organization', 'scope_id' => '101'])->assertNotFound();
    $this->getJson('/api/background-tasks/runs/'.$allowed->id)->assertNotFound();
    $this->postJson('/api/background-tasks/tasks/org.run/runs', ['scope' => 'organization', 'scope_id' => '102'])->assertNotFound();
});

it('returns translated safe validation, conflict, cancellation and retry responses', function () {
    Bus::fake();
    $this->actingAs(actor(1));
    app()->setLocale('uk');
    $this->postJson('/api/background-tasks/tasks/example.run/runs', ['parameters' => ['count' => 'secret-invalid']])
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertDontSee('secret-invalid');
    $id = $this->postJson('/api/background-tasks/tasks/example.run/runs', ['parameters' => ['count' => 2]])->assertAccepted()->json('id');
    $this->postJson('/api/background-tasks/tasks/example.run/runs', ['parameters' => ['count' => 2]])->assertConflict();
    $this->postJson('/api/background-tasks/runs/'.$id.'/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
    $this->postJson('/api/background-tasks/runs/'.$id.'/retry')->assertAccepted()->assertJsonPath('retry_of_id', $id)->assertJsonPath('status', 'queued');
});

it('does not unlock a claimed run on a duplicate queue failure or an unverified heartbeat', function () {
    Bus::fake();
    $run = dispatchExample();
    app(TaskRunStore::class)->claim($run->id);
    (new RunBackgroundTask($run->id, 300))->failed(new RuntimeException('duplicate'));
    expect($run->fresh()->status)->toBe(TaskStatus::Running);
    expect(app(TaskRunStore::class)->confirmAbandoned($run->id))->toBeFalse();

    $run->update(['heartbeat_at' => now()->subHours(2)]);
    expect(app(TaskRunStore::class)->confirmAbandoned($run->id))->toBeTrue()
        ->and($run->fresh()->error_code)->toBe('worker_abandoned')
        ->and($run->fresh()->active_key)->toBeNull();
});

it('records a dispatch failure without exposing the failure or retaining an active lock', function () {
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('private broker credential'));
    expect(fn () => dispatchExample())->toThrow(TaskUnavailableException::class);
    $run = TaskRun::firstOrFail();
    expect($run->status)->toBe(TaskStatus::Failed)
        ->and($run->error_code)->toBe('dispatch_failed')
        ->and($run->active_key)->toBeNull();
});

it('never returns another scope run even through the directory service and rejects overflowing identifiers', function () {
    $run = app(TaskDispatcher::class)->dispatch('org.run', TaskScope::organization(102));
    expect(fn () => app(TaskDirectory::class)->detail(actor(1), TaskScope::organization(101), $run))->toThrow(TaskNotFoundException::class);
    $this->actingAs(actor(1))->getJson('/api/background-tasks/runs/99999999999999999999999')->assertNotFound();
});

it('documents every enabled API operation and resolves schema references', function () {
    $spec = json_decode(file_get_contents(__DIR__.'/../../openapi.json'), true, flags: JSON_THROW_ON_ERROR);
    $expected = [];
    foreach ($spec['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $expected[] = strtoupper($method).' api/background-tasks'.$path;
        }
    }
    $actual = [];
    foreach (app('router')->getRoutes() as $route) {
        if (str_starts_with((string) $route->getName(), 'background-tasks.')) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $actual[] = $method.' '.$route->uri();
            }
        }
    }
    sort($expected);
    sort($actual);
    expect($actual)->toBe($expected);
    array_walk_recursive($spec, function ($value, $key) use ($spec): void {
        if ($key === '$ref') {
            $target = $spec;
            foreach (explode('/', substr($value, 2)) as $segment) {
                expect($target)->toHaveKey($segment);
                $target = $target[$segment];
            }
        }
    });
});

it('uses configuration cron overrides consistently and rejects typos', function () {
    config(['background_tasks.schedule.enabled' => true, 'background_tasks.schedule.overrides' => ['example.run' => '*/5 * * * *', 'org.run' => null]]);
    $registry = app(TaskRegistry::class);
    expect($registry->get('example.run', TaskScope::global())->description()['schedule'])->toBe('*/5 * * * *')
        ->and($registry->get('org.run', TaskScope::organization(101))->schedule)->toBeNull();
    $schedule = new Schedule;
    app(TaskScheduleRegistrar::class)->register($schedule);
    expect(collect($schedule->events())->pluck('expression')->all())->toBe(['*/5 * * * *']);
    expect(fn () => app(TaskDispatcher::class)->scheduled('org.run', TaskScope::organization(101)))->toThrow(TaskConflictException::class);
    config(['background_tasks.schedule.overrides' => ['typo' => '* * * * *']]);
    expect(fn () => (new TaskRegistry)->all())->toThrow(InvalidTaskDefinitionException::class);
});

it('preserves millisecond duration for short tasks', function () {
    Bus::fake();
    $this->travelTo(Carbon::parse('2026-12-23 12:00:00.125000'));
    $run = dispatchExample();
    app(TaskRunStore::class)->claim($run->id);
    $this->travelTo(Carbon::parse('2026-12-23 12:00:00.200000'));
    app(TaskRunStore::class)->complete($run->id, new TaskResult);
    $run->refresh();
    expect($run->getDateFormat())->toBe(TaskRun::DATABASE_DATE_FORMAT)
        ->and($run->started_at->format(TaskRun::DATABASE_DATE_FORMAT))->toBe('2026-12-23 12:00:00.125000')
        ->and($run->finished_at->format(TaskRun::DATABASE_DATE_FORMAT))->toBe('2026-12-23 12:00:00.200000')
        ->and($run->duration_ms)->toBe(75);
    $this->travelBack();
});
