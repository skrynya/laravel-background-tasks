<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Skrynya\Laravel\BackgroundTasks\BackgroundTasksServiceProvider;
use Skrynya\Laravel\FormSchema\FormSchemaServiceProvider;
use Skrynya\Laravel\JsonExtra\JsonExtraServiceProvider;
use Skrynya\Laravel\Permissions\Contracts\PermissionSource;
use Skrynya\Laravel\Permissions\PermissionsServiceProvider;
use Tests\Fixtures\CancelTask;
use Tests\Fixtures\ExampleAuthorizer;
use Tests\Fixtures\ExampleTask;
use Tests\Fixtures\OrgTask;

abstract class TestCase extends BaseTestCase
{
    private ?string $postgresSchema = null;

    protected function getPackageProviders($app): array
    {
        $providers = [FormSchemaServiceProvider::class, JsonExtraServiceProvider::class];
        if (interface_exists(PermissionSource::class)) {
            $providers[] = PermissionsServiceProvider::class;
        }
        $providers[] = BackgroundTasksServiceProvider::class;

        return $providers;
    }

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $config->set('database.default', 'background_tasks_test');
        $url = getenv('BACKGROUND_TASKS_TEST_PG_URL');
        if ($url !== false) {
            if (parse_url($url, PHP_URL_PATH) !== '/background_tasks_test') {
                throw new \RuntimeException('Use dedicated background_tasks_test database.');
            }
            $this->postgresSchema = 'background_tasks_'.bin2hex(random_bytes(8));
            $config->set('database.connections.background_tasks_test', ['driver' => 'pgsql', 'url' => $url, 'prefix' => '', 'search_path' => $this->postgresSchema]);
        } else {
            $config->set('database.connections.background_tasks_test', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        }
        $config->set('cache.default', 'array');
        $config->set('session.driver', 'array');
        $config->set('queue.default', 'sync');
        $config->set('background_tasks.tasks', [ExampleTask::class, OrgTask::class, CancelTask::class]);
        $config->set('permissions.discovery.classes', []);
        $config->set('permissions.discovery.paths', []);
        $config->set('permissions.schedule.enabled', false);
        $config->set('background_tasks.api.enabled', true);
        $config->set('background_tasks.api.authorizer', ExampleAuthorizer::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->postgresSchema !== null) {
            DB::statement('CREATE SCHEMA "'.$this->postgresSchema.'"');
        }
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        if ($this->postgresSchema !== null && $this->app !== null) {
            DB::statement('DROP SCHEMA IF EXISTS "'.$this->postgresSchema.'" CASCADE');
        }
        parent::tearDown();
    }
}
