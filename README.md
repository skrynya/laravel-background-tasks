# Laravel Background Tasks

[Українська](README.uk.md) · [OpenAPI](openapi.json)

Frontend-independent task definitions for Laravel: manually launched and scheduled background work, tracked execution history, progress, result summaries, retries and cooperative cancellation. No Inertia, Vue or organization-package dependency.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/skrynya/laravel-background-tasks.svg?style=flat-square)](https://packagist.org/packages/skrynya/laravel-background-tasks)
[![GitHub Tests Action Status](https://github.com/skrynya/laravel-background-tasks/actions/workflows/tests.yml/badge.svg)](https://github.com/skrynya/laravel-background-tasks/actions?query=workflow%3ATests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/skrynya/laravel-background-tasks.svg?style=flat-square)](https://packagist.org/packages/skrynya/laravel-background-tasks)

## Installation

Requirements: PHP 8.3+ and Laravel 13. The package uses Laravel queues and scheduler, Laravel encryption, Form Schema, JSON Extra and the shared ID generator contract. Select a queue driver and configure a persistent worker; the synchronous driver is useful for development but runs tasks during the request.

```bash
composer require skrynya/laravel-background-tasks
php artisan vendor:publish --tag=background-tasks-config
php artisan vendor:publish --tag=background-tasks-lang
php artisan migrate
php artisan queue:work
```

The migration is loaded automatically. Configure the table and ID generator **before** migrating. The project can override translations in `lang/vendor/background-tasks/{locale}/messages.php`. Keep the application's `APP_KEY` and previous keys available for decrypting stored run parameters.

Run names, icons and public progress/result messages are stored in the non-null `extra` JSON object using `skrynya/laravel-json-extra`. Access them as `$run->name`, `$run->icon` and `$run->message`; the API format is unchanged. Progress and completion update only the message JSON path in the same conditional SQL update as the execution state, preserving other metadata. Parameters remain separately encrypted; result, status and locking fields stay in their own columns. This initial migration describes the new schema; databases created from earlier unpublished versions require a separate data-preserving migration before updating.

## Define and register a task

```php
use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;
use Skrynya\Laravel\FormSchema\Attributes\FormField;
use Skrynya\Laravel\FormSchema\Components\Number;

#[BackgroundTask(
    key: 'inventory.recount',
    name: 'tasks.recount.name',
    description: 'tasks.recount.description',
    icon: 'lucide:calculator',
    category: 'inventory',
    schedule: '0 2 * * *',
    permission: 'inventory.recount',
    timeout: 300,
)]
#[FormField('limit', new Number, labelKey: 'tasks.limit', required: true)]
final class RecountInventory implements Task
{
    public function rules(TaskScope $scope): array
    {
        return ['limit' => ['required', 'integer', 'min:1', 'max:1000']];
    }

    public function execute(TaskContext $context, array $parameters): TaskResult
    {
        $limit = (int) $parameters['limit'];

        for ($current = 0; $current < $limit; $current++) {
            $context->checkpoint();
            // Process one bounded unit of application-owned work.
            $context->progress($current + 1, $limit);
        }

        return new TaskResult(['processed' => $limit], 'Recount complete.');
    }
}
```

In `config/background_tasks.php`:

```php
'tasks' => [App\Tasks\RecountInventory::class],
'schedule' => [
    'enabled' => true,
    'timezone' => 'Europe/Kyiv',
    'on_one_server' => false,
    'scopes' => null,
    'overrides' => [], // task key => cron, DTSTART + RRULE, or null
    'parameters' => ['inventory.recount' => ['limit' => 100]],
    'retention_days' => 30,
    'prune_at' => '02:30',
],
```

Only explicitly registered, concrete, attributed classes implementing `Task` are allowed. Duplicate keys and invalid schedule expressions are rejected. Name and description may be translation keys or literal text; icon, category and optional HEX color are metadata returned by the API. `FormField` attributes describe the UI only. The task's validation rules are authoritative, unknown top-level parameters are rejected, and nested allowlists must be declared explicitly with Laravel rules (e.g. `array:foo,bar`). Task rules and services must validate ownership of any referenced domain resource using the provided scope. Form option providers receive the authorized actor and scope in their context.

Additional attribute options: `scope` (global by default), `manual`, `retryable`, `cancellable`, `allowOverlap` (false by default), `queue`, `timeout`, `color`. A schedule is optional; tasks without one are manual-only unless manual execution is disabled. The trusted schedule overrides map can replace cron with RRULE, RRULE with cron, or disable a schedule with null without redefining a task. Removed definitions are hidden from the API (history remains until retention pruning).

## Calendar schedules (RRULE)

Use the same `schedule` attribute or a config override. Cron strings continue to work unchanged. For example, at 09:00 Kyiv time on the last weekday of every month:

```php
#[BackgroundTask(
    key: 'monthly.report',
    name: 'Monthly report',
    schedule: "DTSTART;TZID=Europe/Kyiv:20270129T090000\nRRULE:FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1",
)]
```

Or every second Monday at 09:00 UTC, for twelve occurrences:

```php
'overrides' => [
    'monthly.report' => "DTSTART:20270104T090000Z\nRRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=MO;COUNT=12",
],
```

- A rule has two lines: a stable `DTSTART` matching the first occurrence, with an explicit IANA `TZID` or UTC `Z`, followed by one `RRULE`. RRULE uses its own timezone; the global scheduler timezone continues to apply to cron only.
- Supported frequencies: `DAILY`, `WEEKLY`, `MONTHLY`, `YEARLY`; calendar selectors such as `BYDAY`, `BYMONTHDAY`, `BYMONTH`, `BYSETPOS`, plus `INTERVAL` and optionally `COUNT` **or** inclusive UTC `UNTIL`. Use cron for hourly/minutely schedules. Seconds must be zero, at most four hour/minute combinations per day, interval up to 100, start from 1970, count/expansion limited to 100,000 occurrences. This is a deliberately bounded scheduling subset of RFC 5545, not a full iCalendar parser (no RDATE/EXDATE or floating/all-day dates).
- Calendar candidates are expanded using [php-rrule](https://github.com/rlanvin/php-rrule). Nonexistent local minutes after selection are skipped and do not consume COUNT; the first instant is used when a local minute repeats at a daylight-saving transition.
- Laravel evaluates RRULE once per scheduler minute, with the same overlap lock, organization scopes and database deduplication by UTC occurrence minute as cron. No automatic catch-up for downtime; COUNT counts calendar occurrences, not successful runs.
- The API returns the original `schedule`, `schedule_type` (`cron`, `rrule` or null) and `next_run_at` (ISO 8601, null when disabled or exhausted). `ScheduleParser::parse($expression)` exposes the same validation and calculation through the `ScheduleExpression` contract. Only trusted application configuration may define a schedule; these endpoints do not edit schedules.

## Dispatch and track

Trusted application code:

```php
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Services\TaskDispatcher;

$run = app(TaskDispatcher::class)->dispatch(
    'inventory.recount',
    TaskScope::global(),
    ['limit' => 50],
    actorId: (string) auth()->id(),
);
```

Every launch creates a run. The queue receives only the run ID and timeout; validated parameters are encrypted in the database. A transaction inserts the run and dispatch happens after commit. The job claims a queued run atomically; duplicate delivery does not execute it twice. A unique active key prevents concurrent runs of the same task and scope unless explicitly opted out. Scheduled launches are deduplicated for the same task, scope and UTC minute.

Statuses: `queued`, `running`, `completed`, `failed`, `cancelled`. Keep work units bounded, call `checkpoint()` before irreversible steps, and use `progress(current, total, message)` or `heartbeat()` between units. Unknown totals are supported with `null`. Task-returned messages and result arrays are **public summaries**: do not include secrets, raw exceptions, or private records. Parameters and exception messages are never returned through the package API. Terminal transitions emit `TaskFinished(runId, status)` for application-specific notifications.

The package does not automatically retry a failed task; retries create a separate linked run with revalidated parameters and leave history intact. Configure Laravel worker timeout and queue retry-after/visibility timeout so work cannot be redelivered while a worker is still executing. Run tasks should be idempotent where feasible; exactly-once external side effects cannot be guaranteed. A queued run can be cancelled atomically. A running task stays running with a cancellation-request flag until it acknowledges a checkpoint; if work finishes before acknowledgement, completion is legitimate. Cancellation cannot undo side effects already performed.

Stale heartbeat is an advisory flag, not proof that the worker stopped. A worker failure before a claim releases the queued run; an uncertain running execution keeps its lock. After independently confirming a stale worker is stopped, trusted operator code may invoke `TaskRunStore::confirmAbandoned($runId)`; it is **not** exposed to HTTP. There is no automatic unlock or queue flush. Pruning is opt-in and removes only old terminal history, never active runs. Use Laravel's `schedule:run` cron or `schedule:work`; do not separately schedule the same attributed job. Enable `on_one_server` only with shared atomic-lock cache support.

## Organization scope and Shortflake

For organization tasks specify `scope: TaskScopeType::Organization` and use `TaskScope::organization($id)`. No organization model, membership table or permission library is assumed. For scheduled organization tasks configure a class implementing `ScheduledScopes::forTask()` returning authorized application scopes; without it, organization tasks are not automatically launched. A scope is part of every history query, lookup and overlap key.

For a JavaScript-safe Shortflake ID, install your generator and configure before migration:

```php
'id_generator' => \Skrynya\Laravel\Shortflake\Identifiers\ShortflakeIdGenerator::class,
```

The package generates IDs via `Skrynya\Laravel\IdGenerator\Contracts\IdGenerator`. With `null`, use the database's ordinary bigint auto-increment. Do not change this option or the table name after migration without a host-side schema migration.

## API and authorization

The API is **disabled by default** and authorizes nothing without a configured `Contracts\TaskAuthorizer`. The host must implement an explicit scope membership and permission check for each `TaskAction` (View, Run, Retry, Cancel). The definition exposes the permission for each operation as `$task->permissionFor($action)`; the existing optional common key remains available as `$task->metadata->permission`. A viewing permission is required for every operation; retry additionally requires Run and Retry. Unknown/unauthorized tasks and runs are hidden as 404. Example wiring:

```php
'api' => [
    'enabled' => true,
    'prefix' => 'api/background-tasks',
    'domain' => env('API_DOMAIN'),
    'middleware' => ['api', 'auth:sanctum', 'throttle:60,1'],
    'authorizer' => App\Authorization\BackgroundTaskAuthorizer::class,
],
```

Use the authentication guard available to your host; Sanctum is an example, not a dependency. For session-authenticated routes use the appropriate web/CSRF middleware. Set the optional domain to a hostname, not a URL. Keep the read-only directory API private and use HTTPS in production.

The host authorizer must implement:

```php
public function allows(
    \Illuminate\Contracts\Auth\Authenticatable $user,
    \Skrynya\Laravel\BackgroundTasks\Enums\TaskAction $action,
    \Skrynya\Laravel\BackgroundTasks\Data\TaskScope $scope,
    \Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition $task,
): bool {
    // Check both scope membership and the requested permission.
    return Gate::forUser($user)->allows(
        'background-tasks.authorize-scope',
        [$scope, $task->permissionFor($action), $action],
    );
}
```

The host must define this Gate ability to check membership and the supplied permission in that exact scope; an absent ability denies access. Do not use a global permission lookup alone for organization tasks, and never trust an organization ID provided by a client without this check.

### Optional Laravel Permissions integration

Install a release of [Laravel Permissions](https://packagist.org/packages/skrynya/laravel-permissions) with `PermissionSource` support (2026.12.2 or later):

```bash
composer require skrynya/laravel-permissions:^2026.12.2
```

Enable discovery in `config/background_tasks.php`:

```php
'permissions' => [
    'enabled' => true,
    'guard' => 'web',
],
```

For a task with no explicit permission key, the default is `background-tasks.{task-key}.{action}` (view, run, retry, cancel). The existing `permission: 'inventory.recount'` remains a common key for all actions. You may override individual actions:

```php
#[BackgroundTask(
    key: 'inventory.recount',
    name: 'Recount inventory',
    scope: TaskScopeType::Organization,
    permissions: [
        'view' => 'inventory.recount.view',
        'run' => 'inventory.recount.run',
        'retry' => 'inventory.recount.retry',
        'cancel' => 'inventory.recount.cancel',
    ],
)]
```

The package tags its `BackgroundTaskPermissionSource` automatically when Laravel Permissions supports that contract. Only allowlisted task definitions and supported actions are discovered; the legacy common key is deduplicated. A retryable task requires the run permission even when manual starts are disabled. Global and organization definitions go to their respective configured catalogs with the selected guard. The existing `SyncPermissionsJob` (including onboarding or its periodic schedule) synchronizes them; no extra scheduler or migration is needed. Configure the permission storage before running synchronization. Enablement fails during package registration when the required source contract is missing.

This integration **only registers permission definitions**. It never assigns grants, changes a role or authorizes a request. Your `TaskAuthorizer` still verifies scope membership and the permission returned by `permissionFor()` using your application's permission system; it must not treat a catalog record as a grant.

Relative routes (prefix configurable):

| Method | Path | Purpose |
| --- | --- | --- |
| GET | /tasks | Definitions, latest run, allowed form schemas and statistics |
| GET | /runs | Paginated history; filter key, status, page, per_page |
| GET | /runs/{run} | Public details, progress, available actions |
| POST | /tasks/{key}/runs | Validate inputs and enqueue, HTTP 202 |
| POST | /runs/{run}/retry | Enqueue linked retry, HTTP 202 |
| POST | /runs/{run}/cancel | Cancel queued or request cooperative cancellation |

Use `scope=organization&scope_id=101` for GET requests; for POST include `{"scope":"organization","scope_id":"101"}` in JSON together with parameters when launching. The global scope is the default. IDs are strings when used as organization scope identifiers. The UI can render icons and forms from the API and poll while a run is active. A 202 response means accepted, not necessarily completed. No arbitrary class names, commands, or error traces are accepted or returned. `openapi.json` documents the response and authorization boundaries.

## Development

```bash
composer install
composer test
composer format
```

Pest uses an in-memory SQLite database by default. For PostgreSQL set `BACKGROUND_TASKS_TEST_PG_URL` to a dedicated `background_tasks_test` database. The tests use an isolated schema. CI tests supported PHP/Laravel combinations and PostgreSQL separately. No existing application's migrations or records are modified by package installation until the host runs its migration.
