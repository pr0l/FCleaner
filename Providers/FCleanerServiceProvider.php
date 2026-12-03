<?php

namespace Modules\FCleaner\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Modules\FCleaner\Console\Clean;
use Modules\FCleaner\Console\PurgeFiles;
use Modules\FCleaner\Console\RunSchedules;
use Modules\FCleaner\Services\CustomerIntakeLock;

class FCleanerServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(CustomerIntakeLock::class);
    }

    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'fcleaner');
        $this->loadRoutesFrom(__DIR__.'/../Http/routes.php');
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        \Eventy::addAction('menu.manage.append', function () {
            if (auth()->user() && auth()->user()->isAdmin()) {
                echo view('fcleaner::menu')->render();
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Clean::class, RunSchedules::class, PurgeFiles::class]);
            $this->app['events']->listen(CommandStarting::class, function ($event) {
                if ($event->command === 'freescout:fetch-emails') {
                    $this->app->make(CustomerIntakeLock::class)->startIntake();
                }
            });
            $this->app['events']->listen(CommandFinished::class, function ($event) {
                if ($event->command === 'freescout:fetch-emails') {
                    $this->app->make(CustomerIntakeLock::class)->finishIntake();
                }
            });
        }
        \Eventy::addFilter('schedule', function ($schedule) {
            $schedule->command('fcleaner:run-scheduled')->everyMinute()->runInBackground();
            $schedule->command('fcleaner:purge-files')->everyMinute()->runInBackground();

            return $schedule;
        });
    }
}
