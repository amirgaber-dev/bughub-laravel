<?php

namespace AmirGaberDev\BugHub;

use AmirGaberDev\BugHub\Console\DeployedCommand;
use AmirGaberDev\BugHub\Console\InstallCommand;
use AmirGaberDev\BugHub\Console\PrunePushesCommand;
use AmirGaberDev\BugHub\Console\PruneRequestsCommand;
use AmirGaberDev\BugHub\Console\SetupCommand;
use AmirGaberDev\BugHub\Http\Middleware\TraceRequests;
use AmirGaberDev\BugHub\Listeners\LogNotification;
use AmirGaberDev\BugHub\Support\ErrorPage;
use AmirGaberDev\BugHub\Support\ExceptionReporter;
use AmirGaberDev\BugHub\Support\RequestRecorder;
use AmirGaberDev\BugHub\View\Components\Widget;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Throwable;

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

        $router = $this->app['router'];
        $router->aliasMiddleware('bughub.trace', TraceRequests::class);

        if (! config('bughub.enabled')) {
            return;
        }

        if (config('bughub.trace.cors') !== false) {
            $this->allowTraceHeaderInCors();
        }

        if (config('bughub.request_log.enabled')) {
            Event::listen(QueryExecuted::class, fn ($e) => RequestRecorder::current()?->query($e));
            Event::listen(MessageLogged::class, fn ($e) => RequestRecorder::current()?->logged($e));
            if (config('bughub.trace.auto') !== false) {
                // After every provider has booted: some (Sanctum) re-sync the kernel's groups into the router and would drop an earlier push.
                $this->app->booted(function () use ($router) {
                    $router->pushMiddlewareToGroup('api', 'bughub.trace');
                    if (config('bughub.trace.web') !== false) {
                        $router->pushMiddlewareToGroup('web', 'bughub.trace:traced');
                    }
                });
            }
        }

        if (config('bughub.exceptions.enabled')) {
            $this->reportExceptions();
        }
        Event::listen(RequestHandled::class, [ErrorPage::class, 'handled']);
        $this->app->terminating(fn () => ErrorPage::finish());

        if (config('bughub.widget.enabled')) {
            // the page's Blade file, for the widget: the first view a request makes
            Event::listen(\Illuminate\Routing\Events\RouteMatched::class, fn () => Widget::forgetView());
            Event::listen('creating: *', function (string $event, array $data) {
                if (($data[0] ?? null) instanceof \Illuminate\View\View) {
                    Widget::noteView($data[0]);
                }
            });
        }

        Route::group([], $root . '/routes/hub.php');

        if (config('bughub.page.auto_register')) {
            Route::middleware((array) config('bughub.page.middleware'))->group(fn () => BugHub::pageRoutes());
        }

        if (config('bughub.push_log.enabled') && config('bughub.push_log.listen_notifications')) {
            Event::listen([NotificationSent::class, NotificationFailed::class], LogNotification::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, SetupCommand::class, DeployedCommand::class, PrunePushesCommand::class, PruneRequestsCommand::class]);
            if (config('bughub.push_log.schedule')) {
                $this->callAfterResolving(Schedule::class, fn (Schedule $s) => $s->command('bughub:prune-pushes')->daily());
            }
            if (config('bughub.request_log.enabled') && config('bughub.request_log.schedule')) {
                $this->callAfterResolving(Schedule::class, fn (Schedule $s) => $s->command('bughub:prune-requests')->daily());
            }
        }
    }

    /** Every exception the app reports goes to the hub (ExceptionReporter), with what was running: a job, a command, a scheduled task. */
    protected function reportExceptions(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(function (Throwable $e) {
                    ExceptionReporter::capture($e);
                });
            }
        });
        Event::listen(MessageLogged::class, [ExceptionReporter::class, 'logged']);
        Event::listen(JobProcessing::class, fn ($e) => ExceptionReporter::running('job', $e->job->resolveName()));
        Event::listen(JobProcessed::class, fn () => ExceptionReporter::running('job', null));
        // a command may call another one: the outer one's name comes back after it
        $commands = [];
        Event::listen(CommandStarting::class, function ($e) use (&$commands) {
            $commands[] = (string) $e->command;
            ExceptionReporter::running('command', (string) $e->command);
        });
        Event::listen(CommandFinished::class, function () use (&$commands) {
            array_pop($commands);
            ExceptionReporter::running('command', end($commands) ?: null);
        });
        Event::listen(ScheduledTaskStarting::class, fn ($e) => ExceptionReporter::running('schedule', $e->task->getSummaryForDisplay()));
        Event::listen(ScheduledTaskFinished::class, fn () => ExceptionReporter::running('schedule', null));
        $this->app->terminating(fn () => ExceptionReporter::flush());
    }

    /**
     * A front end on another origin sends `X-BugHub-Trace` with its API calls; the browser asks first (preflight) and
     * Laravel's HandleCors answers from `cors.allowed_headers`. `['*']` (Laravel's default) already allows it; a list
     * gets the header added. HandleCors reads the config on each request, so this holds for every request.
     */
    protected function allowTraceHeaderInCors(): void
    {
        $config = $this->app['config'];
        $headers = $config->get('cors.allowed_headers');
        if (! is_array($headers) || in_array('*', $headers, true)) {
            return;
        }
        foreach ($headers as $h) {
            if (is_string($h) && strcasecmp($h, 'X-BugHub-Trace') === 0) {
                return;
            }
        }
        $headers[] = 'X-BugHub-Trace';
        $config->set('cors.allowed_headers', $headers);
    }
}
