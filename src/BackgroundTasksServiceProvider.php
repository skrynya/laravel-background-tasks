<?php

namespace Skrynya\Laravel\BackgroundTasks;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Skrynya\Laravel\BackgroundTasks\Exceptions\InvalidTaskDefinitionException;
use Skrynya\Laravel\BackgroundTasks\Http\TaskController;
use Skrynya\Laravel\BackgroundTasks\Integrations\Permissions\BackgroundTaskPermissionSource;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRegistry;
use Skrynya\Laravel\BackgroundTasks\Services\TaskScheduleRegistrar;
use Skrynya\Laravel\Permissions\Contracts\PermissionSource;

final class BackgroundTasksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/background_tasks.php', 'background_tasks');
        $this->app->singleton(TaskRegistry::class);

        if (interface_exists(PermissionSource::class)) {
            $this->app->tag(BackgroundTaskPermissionSource::class, PermissionSource::class);
        } elseif (config('background_tasks.permissions.enabled')) {
            throw new InvalidTaskDefinitionException('Install Laravel Permissions with PermissionSource support before enabling discovery.');
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'background-tasks');
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/background_tasks.php' => config_path('background_tasks.php')], 'background-tasks-config');
            $this->publishes([__DIR__.'/../lang' => $this->app->langPath('vendor/background-tasks')], 'background-tasks-lang');
        }

        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $this->app->make(TaskScheduleRegistrar::class)->register($schedule));
        if (! config('background_tasks.api.enabled') || $this->app->routesAreCached()) {
            return;
        }

        $routes = Route::middleware(config('background_tasks.api.middleware', []))
            ->prefix(config('background_tasks.api.prefix'))->name('background-tasks.');
        if ($domain = config('background_tasks.api.domain')) {
            $routes->domain($domain);
        }
        $routes->group(function (): void {
            Route::get('tasks', [TaskController::class, 'index'])->name('tasks.index');
            Route::get('runs', [TaskController::class, 'runs'])->name('runs.index');
            Route::get('runs/{run}', [TaskController::class, 'show'])->whereNumber('run')->name('runs.show');
            Route::post('tasks/{key}/runs', [TaskController::class, 'run'])->where('key', '[a-z][a-z0-9._-]{0,119}')->name('runs.store');
            Route::post('runs/{run}/retry', [TaskController::class, 'retry'])->whereNumber('run')->name('runs.retry');
            Route::post('runs/{run}/cancel', [TaskController::class, 'cancel'])->whereNumber('run')->name('runs.cancel');
        });
    }
}
