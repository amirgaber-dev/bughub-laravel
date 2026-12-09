<?php

namespace AmirGaberDev\BugHub;

use AmirGaberDev\BugHub\Contracts\AccountResolver;
use AmirGaberDev\BugHub\Contracts\PushSender;
use AmirGaberDev\BugHub\Models\PushLog;
use AmirGaberDev\BugHub\Support\Account;
use Closure;
use Illuminate\Support\Facades\Route;

/** The project's entry points: push log, page switches, routes. */
class BugHub
{
    private static ?Closure $pageEnabled = null;

    private static ?Closure $pageAuthorize = null;

    private static ?Closure $widgetVisible = null;

    private static ?Closure $identity = null;

    public static function resolver(): ?AccountResolver
    {
        $class = config('bughub.account_resolver');

        return $class ? app($class) : null;
    }

    public static function pushSender(): ?PushSender
    {
        $class = config('bughub.push_sender');

        return $class ? app($class) : null;
    }

    /**
     * Records a push sent to an account. Never throws: a push must not fail because its log did.
     *
     * @param Account|object|null $notifiable an Account, or a model the AccountResolver can identify
     */
    public static function logPush(object|null $notifiable, ?string $type, ?string $platform, string $result, ?int $code = null, ?string $error = null): void
    {
        try {
            if (! config('bughub.enabled') || ! config('bughub.push_log.enabled') || ! $notifiable) {
                return;
            }
            $account = $notifiable instanceof Account ? $notifiable : self::resolver()?->identify($notifiable);
            if (! $account) {
                return;
            }
            PushLog::create([
                'account_type' => $account->type,
                'account_id'   => (string) $account->id,
                'type'         => $type ? mb_substr($type, 0, 80) : null,
                'platform'     => $platform ? mb_substr($platform, 0, 20) : null,
                'result'       => mb_substr($result, 0, 20),
                'http_code'    => $code,
                'error'        => $error ? mb_substr($error, 0, 190) : null,
                'created_at'   => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The last pushes sent to an account, newest first. */
    public static function recentPushes(Account $account, int $limit = 20): array
    {
        return PushLog::where('account_type', $account->type)->where('account_id', (string) $account->id)
            ->latest('id')->limit($limit)->get()
            ->map(fn ($p) => array_filter([
                'at' => $p->created_at?->toIso8601String(), 'type' => $p->type, 'platform' => $p->platform,
                'result' => $p->result, 'http_code' => $p->http_code, 'error' => $p->error,
            ], fn ($v) => $v !== null))->all();
    }

    /* ----------------------------------------------------------- switches the project sets (a dashboard setting) */

    /** Full name of a page route (`index|show|reply|status`), including any name prefix of the group it is registered in. */
    public static function pageRoute(string $action): string
    {
        $current = request()->route()?->getName();
        if ($current && preg_match('/^(.*?)(index|show|reply|status)$/', $current, $m) && str_ends_with($m[1], config('bughub.page.name'))) {
            return $m[1] . $action;
        }

        return config('bughub.page.name') . $action;
    }

    /** The in-project page is on when config says so, or this closure says so. */
    public static function pageEnabledUsing(?Closure $callback): void
    {
        self::$pageEnabled = $callback;
    }

    /** Who may open the page: (Request) → bool. Use it for the project's own permission. */
    public static function authorizePageUsing(?Closure $callback): void
    {
        self::$pageAuthorize = $callback;
    }

    public static function showWidgetUsing(?Closure $callback): void
    {
        self::$widgetVisible = $callback;
    }

    /** The widget's identity: () → ['id' => , 'name' => , 'email' => ] or null. Default: the widget guard's user. */
    public static function identityUsing(?Closure $callback): void
    {
        self::$identity = $callback;
    }

    public static function pageEnabled(): bool
    {
        if (! config('bughub.enabled')) {
            return false;
        }

        return self::$pageEnabled ? (bool) (self::$pageEnabled)() : (bool) config('bughub.page.enabled');
    }

    public static function pageAuthorized($request): bool
    {
        if (self::$pageAuthorize && ! (self::$pageAuthorize)($request)) {
            return false;
        }
        $ability = config('bughub.page.ability');
        if ($ability) {
            $user = $request->user();

            return $user && app(\Illuminate\Contracts\Auth\Access\Gate::class)->forUser($user)->allows($ability);
        }

        return true;
    }

    public static function widgetVisible(): bool
    {
        if (! config('bughub.enabled') || ! config('bughub.widget.enabled') || ! config('bughub.hub_url')) {
            return false;
        }

        return self::$widgetVisible ? (bool) (self::$widgetVisible)() : true;
    }

    public static function identity(): ?array
    {
        if (self::$identity) {
            return (self::$identity)();
        }
        $user = auth(config('bughub.widget.guard'))->user();
        if (! $user) {
            return null;
        }

        return ['id' => $user->getAuthIdentifier(), 'name' => $user->name ?? null, 'email' => $user->email ?? null];
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$pageEnabled = self::$pageAuthorize = self::$widgetVisible = self::$identity = null;
    }

    /**
     * Registers the in-project page routes inside the current route group (for projects whose admin has its own
     * group, middleware and permission registry). Names: `<config page.name>index|show|reply|status`.
     *
     * @param array $options prefix, middleware, name (replace the config values)
     */
    public static function pageRoutes(array $options = []): void
    {
        $cfg = array_merge(config('bughub.page'), $options);
        $actions = $cfg['route_actions'] ?? [];
        $c = '\\' . Http\Controllers\ReportsPageController::class;
        $with = fn (string $key, string $name, string $method) => array_merge($actions[$key] ?? [], ['uses' => $c . '@' . $method, 'as' => $cfg['name'] . $name]);

        $register = function () use ($with) {
            Route::get('/', $with('index', 'index', 'index'));
            Route::get('{id}', $with('show', 'show', 'show'))->whereNumber('id');
            Route::post('{id}/reply', $with('reply', 'reply', 'reply'))->whereNumber('id');
            Route::post('{id}/status', $with('status', 'status', 'status'))->whereNumber('id');
        };
        $group = ['prefix' => $cfg['prefix']];
        if (! empty($options['middleware'])) {
            $group['middleware'] = $options['middleware'];
        }
        Route::group($group, function () use ($register) {
            Route::middleware(Http\Middleware\EnsurePageEnabled::class)->group($register);
        });
    }
}
