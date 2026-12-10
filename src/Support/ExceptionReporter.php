<?php

namespace AmirGaberDev\BugHub\Support;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\View\Components\Widget;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Every exception the app reports (what Laravel logs as unexpected) goes to the hub by itself: pages, the API, queue
 * jobs, commands, the scheduler. It is sent after the response (a job or a command: at once), in a few seconds at
 * most, capped (ExceptionGate), and anything that goes wrong here stays here: it never breaks the app, and the
 * agent's own failures are never reported.
 */
class ExceptionReporter
{
    /** At most this many in one request or job. */
    private const MAX = 5;

    /** @var array<int, array{e: Throwable, at: string, where: array}> */
    private static array $pending = [];

    private static ?\WeakMap $seen = null;

    private static bool $sending = false;

    private static bool $shutdown = false;

    /** What is running now, in a console process: `[kind => name]`. */
    private static array $running = [];

    public static function reset(): void
    {
        self::$pending = self::$running = [];
        self::$seen = null;
        self::$sending = false;
    }

    /* ---------------------------------------------------------------------------------------- what is running */

    public static function running(string $kind, ?string $name): void
    {
        if ($name === null) {
            unset(self::$running[$kind]);
        } else {
            self::$running[$kind] = mb_substr($name, 0, 190);
        }
    }

    /* ---------------------------------------------------------------------------------------- capturing */

    /** A log line that carries an exception (`Log::error('…', ['exception' => $e])`), for what the handler does not see. */
    public static function logged(MessageLogged $event): void
    {
        try {
            $e = $event->context['exception'] ?? null;
            if ($e instanceof Throwable && in_array($event->level, ['error', 'critical', 'alert', 'emergency'], true)
                && app(ExceptionHandler::class)->shouldReport($e)) {
                self::capture($e);
            }
        } catch (Throwable) {
        }
    }

    public static function capture(Throwable $e): void
    {
        try {
            RequestRecorder::current()?->exception($e);
            if (self::$sending || ! self::on() || count(self::$pending) >= self::MAX || self::ignored($e)) {
                return;
            }
            self::$seen ??= new \WeakMap();
            if (isset(self::$seen[$e])) {
                return;
            }
            self::$seen[$e] = true;
            self::$pending[] = ['e' => $e, 'at' => now()->toIso8601String(), 'where' => self::$running];
            unset(self::$running['job']);
            if (! self::inRequest()) {
                self::flush();

                return;
            }
            // a fatal error ends the request before its terminating callbacks
            if (! self::$shutdown) {
                self::$shutdown = true;
                register_shutdown_function(fn () => self::flush());
            }
        } catch (Throwable) {
        }
    }

    /** @return Throwable[] captured in this request and not sent yet */
    public static function pending(): array
    {
        return array_column(self::$pending, 'e');
    }

    private static function on(): bool
    {
        $app = app();
        if ($app->runningUnitTests() && ! config('bughub.exceptions.in_tests')) {
            return false;   // the app's own test suite is not the app
        }

        return config('bughub.enabled') && config('bughub.exceptions.enabled') && (new HubClient())->configured();
    }

    private static function ignored(Throwable $e): bool
    {
        foreach ([\Symfony\Component\Console\Exception\ExceptionInterface::class, ...(array) config('bughub.exceptions.ignore')] as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return self::own($e);
    }

    /** From the agent itself: thrown in its code, or under it. Its trace middleware is above every request, that says nothing. */
    private static function own(Throwable $e): bool
    {
        if (str_starts_with($e->getFile(), dirname(__DIR__) . '/')) {
            return true;
        }
        foreach ($e->getTrace() as $f) {
            $class = (string) ($f['class'] ?? '');
            if (str_starts_with($class, 'AmirGaberDev\\BugHub\\') && ! str_starts_with($class, 'AmirGaberDev\\BugHub\\Http\\Middleware\\') && ! str_starts_with($class, 'AmirGaberDev\\BugHub\\Tests\\')) {
                return true;
            }
        }

        return false;
    }

    private static function inRequest(): bool
    {
        return ! app()->runningInConsole() || (app()->runningUnitTests() && request()->route());
    }

    /* ---------------------------------------------------------------------------------------- sending */

    public static function flush(): void
    {
        if (! self::$pending || self::$sending) {
            return;
        }
        self::$sending = true;
        $items = self::$pending;
        self::$pending = [];
        try {
            $list = [];
            foreach ($items as $item) {
                try {
                    $x = self::describe($item['e'], $item['at'], $item['where']);
                } catch (Throwable) {
                    continue;
                }
                $count = ExceptionGate::pass(sha1(implode('|', [$x['class'], $x['app_file'] ?? $x['file'], $x['app_line'] ?? $x['line'], $x['request']['route'] ?? $x['job'] ?? $x['command'] ?? ''])));
                if ($count > 0) {
                    $list[] = $x + ['count' => $count];
                }
            }
            if ($list) {
                $answer = (new HubClient((int) config('bughub.exceptions.timeout', 3)))->post('exceptions', ['exceptions' => self::utf8($list)]);
                if (($answer['data']['enabled'] ?? true) === false) {
                    ExceptionGate::pause(600);   // switched off in the hub
                }
            }
        } catch (Throwable $e) {
            // the hub is down (a minute), or is older than this agent
            ExceptionGate::pause($e->getCode() === 404 ? 3600 : 60);
        } finally {
            self::$sending = false;
        }
    }

    private static function utf8(mixed $v): mixed
    {
        return is_array($v) ? array_map([self::class, 'utf8'], $v) : (is_string($v) ? mb_scrub($v, 'UTF-8') : $v);
    }

    /* ---------------------------------------------------------------------------------------- what is sent */

    public static function describe(Throwable $thrown, string $at, array $where = []): array
    {
        $e = RequestRecorder::root($thrown);
        $x = RequestRecorder::describe($e) + ['at' => $at];
        [$file, $line] = RequestRecorder::appFrame($thrown, $e);
        if ($file !== null) {
            $x += ['app_file' => $file, 'app_line' => $line];
        }
        $previous = [];
        for ($p = $e->getPrevious(); $p && count($previous) < 5; $p = $p->getPrevious()) {
            $previous[] = array_diff_key(RequestRecorder::describe($p), ['trace' => 1]);
        }
        $query = RequestRecorder::queryError($e);
        $request = self::inRequest() ? request() : null;
        $screen = $request ? self::safely(fn () => Widget::screen()) ?? [] : [];
        $auth = $request && Sanitizer::isAuthPath($request->path());
        $recorder = $request?->attributes->get('bughub.recorder');

        return array_filter($x + [
            'kind'     => isset($where['job']) ? 'job' : ($request ? 'request' : (isset($where['schedule']) ? 'schedule' : 'command')),
            'previous' => $previous,
            'sql'      => $query ? array_filter([
                'sql'        => RequestRecorder::sql($query->getSql()),
                'bindings'   => RequestRecorder::bindings($query->getSql(), $query->getBindings()),
                'error'      => RequestRecorder::message($query),
                'connection' => $query->connectionName ?? null,
            ]) : null,
            'request'  => $request ? array_filter([
                'method'     => $request->method(),
                'path'       => Sanitizer::clean(mb_substr($request->getRequestUri(), 0, 1000), null, $auth),
                'route'      => $request->route()?->getName(),
                'uri'        => $request->route()?->uri(),
                'controller' => $screen['action'] ?? null,
                'view'       => $screen['view'] ?? null,
                'status'     => $thrown instanceof HttpExceptionInterface ? $thrown->getStatusCode() : 500,
                'body'       => self::safely(fn () => RequestRecorder::requestBody($request, $auth)),
            ]) : null,
            'account'  => $request ? self::account($request, $query !== null || $e instanceof \PDOException) : null,
            'trace_id' => $recorder instanceof RequestRecorder ? $recorder->traceId : RequestRecorder::cleanTraceId($request?->header('X-BugHub-Trace')),
            'job'      => $where['job'] ?? null,
            'schedule' => $where['schedule'] ?? null,
            'command'  => $request ? null : ($where['command'] ?? null),
            'commit'   => self::safely(fn () => Widget::commit()),
            'part'     => config('bughub.exceptions.part') ?: config('bughub.deploy.part'),
            'env'      => (string) app()->environment(),
            'laravel'  => app()->version(),
            'php'      => PHP_VERSION,
        ], fn ($v) => $v !== null && $v !== [] && $v !== '');
    }

    /** Who it happened to: the type and id, the phone masked. `$plain`: the database is what failed, ask it nothing. */
    private static function account(Request $request, bool $plain): ?array
    {
        $account = self::safely(function () use ($request, $plain) {
            $user = $request->user();
            $known = $user && ! $plain ? BugHub::resolver()?->identify($user) : null;

            return $known ?? BugHub::adminAccount() ?? ($user ? new Account(Str::snake(class_basename($user)), $user->getAuthIdentifier(), null, $user->phone ?? null) : null);
        });

        return $account ? array_filter(['type' => $account->type, 'id' => (string) $account->id, 'phone' => Phone::mask($account->phone)], fn ($v) => $v !== null) : null;
    }

    private static function safely(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return null;
        }
    }
}
