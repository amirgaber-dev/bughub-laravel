<?php

namespace AmirGaberDev\BugHub;

use AmirGaberDev\BugHub\Console\DeployedCommand;
use AmirGaberDev\BugHub\Console\InstallCommand;
use AmirGaberDev\BugHub\Console\PrunePushesCommand;
use AmirGaberDev\BugHub\Listeners\LogNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class BugHubServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // deep merge: a project that sets only `push_log.listen_notifications` keeps the other defaults of that group
        $defaults = require __DIR__ . '/../config/bughub.php';
        $project = $this->app['config']->get('bughub', []);
        $merged = $defaults;
        foreach ($project as $key => $value) {
            $merged[$key] = is_array($value) && is_array($defaults[$key] ?? null) && ! array_is_list($value) ? array_replace($defaults[$key], $value) : $value;
        }
        $this->app['config']->set('bughub', $merged);
    }

    public function boot(): void
    {
        $root = __DIR__ . '/..';
        $this->loadViewsFrom($root . '/resources/views', 'bughub');
        $this->loadTranslationsFrom($root . '/resources/lang', 'bughub');
        $this->loadMigrationsFrom($root . '/database/migrations');
        Blade::componentNamespace('AmirGaberDev\\BugHub\\View\\Components', 'bughub');

        $this->publishes([$root . '/config/bughub.php' => config_path('bughub.php')], 'bughub-config');
        $this->publishes([$root . '/database/migrations' => database_path('migrations')], 'bughub-migrations');
        $this->publishes([$root . '/resources/views' => resource_path('views/vendor/bughub')], 'bughub-views');
        $this->publishes([$root . '/resources/lang' => $this->app->langPath('vendor/bughub')], 'bughub-lang');

        if (! config('bughub.enabled')) {
            return;
        }

        Route::group([], $root . '/routes/hub.php');

        if (config('bughub.page.auto_register')) {
            Route::middleware((array) config('bughub.page.middleware'))->group(fn () => BugHub::pageRoutes());
        }

        if (config('bughub.push_log.enabled') && config('bughub.push_log.listen_notifications')) {
            Event::listen([NotificationSent::class, NotificationFailed::class], LogNotification::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, DeployedCommand::class, PrunePushesCommand::class]);
            if (config('bughub.push_log.schedule')) {
                $this->callAfterResolving(Schedule::class, fn (Schedule $s) => $s->command('bughub:prune-pushes')->daily());
            }
        }
    }
}
