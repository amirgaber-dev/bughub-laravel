<?php

return [
    /*
     | Master switch of the agent: the signed enrich / notify routes, the push log and the deploy command.
     */
    'enabled' => env('BUGHUB_ENABLED', true),

    /*
     | The hub (the central bug platform) and this project's identity in it.
     | `server_key` signs both ways (hub → this server and this server → hub).
     */
    'hub_url'    => env('BUGHUB_URL', ''),
    'project'    => env('BUGHUB_PROJECT', ''),      // the project's slug in the hub
    'server_key' => env('BUGHUB_SERVER_KEY', ''),

    // a signed request with a timestamp further than this many seconds off is refused
    'clock_skew' => 300,

    // routes the hub calls: POST {prefix}/enrich and POST {prefix}/notify
    'route_prefix' => 'bughub',
    'route_middleware' => [],

    /*
     | The project's hooks (classes resolved from the container).
     */
    'account_resolver'  => null,   // AmirGaberDev\BugHub\Contracts\AccountResolver
    'context_providers' => [],     // AmirGaberDev\BugHub\Contracts\ContextProvider[]
    'push_sender'       => null,   // AmirGaberDev\BugHub\Contracts\PushSender

    /*
     | Server log lines (newest files first, only the tail of each is read).
     */
    'logs' => [
        'glob'        => storage_path('logs/laravel*.log'),   // daily and single files
        'minutes'     => 10,                                  // window before «now» (plus happened_ago)
        'tail_bytes'  => 2 * 1024 * 1024,                     // only the end of each file is read
        'max_entries' => 60,
        'max_bytes'   => 64 * 1024,
        'files'       => 2,                                   // newest files read
    ],

    /*
     | The push log: what was sent to an account, kept for the reports' evidence.
     */
    'push_log' => [
        'enabled'           => true,
        'table'             => 'bughub_push_log',
        'connection'        => null,
        'keep_days'         => 3,
        'listen_notifications' => true,   // NotificationSent / NotificationFailed (turn off when the project calls BugHub::logPush itself)
        'schedule'          => true,      // prune daily from the scheduler
    ],

    /*
     | The request log: the requests of the app's accounts and of traced requests (the `X-BugHub-Trace` header the
     | SDKs send), with bodies (sanitized, 4 KB each), and for traced ones their SQL and the exceptions reported.
     | The `bughub.trace` middleware records them; it is pushed onto the `api` group (and as `bughub.trace:traced`,
     | traced requests only, onto `web`) unless `trace.auto` is false (then add it to the routes you want yourself).
     */
    'request_log' => [
        'enabled'    => true,
        'table'      => 'bughub_requests',
        'connection' => null,
        'keep'       => 50,       // rows kept per account
        'days'       => 3,        // rows older than this are pruned
        'schedule'   => true,     // prune daily from the scheduler
    ],
    'trace' => [
        'auto' => true,
        // also on the `web` group, for the dashboard pages the web SDK reports from: there only traced requests (the
        // page's own calls carrying `X-BugHub-Trace`) and pages that fail are recorded, never every page view
        'web'  => true,
        // add X-BugHub-Trace to `cors.allowed_headers` when that list is not `['*']`, so a front end on another origin
        // (a Nuxt / Next.js / Vue app calling this API) may send it
        'cors' => true,
    ],

    /*
     | Automatic errors: every exception the app reports (what Laravel logs as unexpected: not a 404, a validation
     | error or a missing sign-in) goes to the hub by itself, from pages, the API, queue jobs, commands and the
     | scheduler. Sent after the response, capped, secrets removed. The project has its own switch in the hub too.
     */
    'exceptions' => [
        'enabled'    => env('BUGHUB_EXCEPTIONS', true),
        'ignore'     => [],      // exception classes (or parents) that never go to the hub
        'part'       => null,    // the project's part they belong to (default: deploy.part)
        'timeout'    => 3,       // seconds a send may take; after a failed one nothing is tried for a minute
        'per_minute' => 30,      // sends a minute; the rest are only counted
        'in_tests'   => false,   // the app's own test suite sends nothing
        'state_file' => storage_path('app/bughub/exceptions.json'),
    ],

    /*
     | `php artisan bughub:deployed`: the commits since the last deploy go to the hub.
     */
    'deploy' => [
        'part'       => 'backend',
        'state_file' => storage_path('app/bughub/last-deployed-sha'),
        'max_commits' => 500,
        'git_path'   => null,                      // default base_path()
    ],

    /*
     | <x-bughub::widget />: the report button, where the tag is (a header, a menu). Before </body>:
     | <x-bughub::widget floating />, a floating button. BUGHUB_WIDGET_FLOATING in .env says more than the tag.
     */
    'widget' => [
        'enabled'   => env('BUGHUB_WIDGET', true),
        // the web SDK (amirgaber-dev/bughub-web): a full URL, or a path on the hub (e.g. /web/bughub.js)
        'script'    => env('BUGHUB_WIDGET_SCRIPT', 'https://cdn.jsdelivr.net/gh/amirgaber-dev/bughub-web@v0.2.0/dist/bughub.iife.js'),
        'guard'     => null,                   // the admin guard whose user is the identity
        'label'     => env('BUGHUB_WIDGET_LABEL'),          // default: the translation bughub::messages.widget_button
        'part'      => 'dashboard',            // the part a report from the dashboard starts with (the tester may change it)
        'variant'   => 'dashboard',            // sent as `app`
        'floating'  => env('BUGHUB_WIDGET_FLOATING'),       // true: the SDK's draggable floating button, false: the one where the tag is; unset: as the tag says
        'primary'   => env('BUGHUB_WIDGET_PRIMARY'),        // the SDK's colour; default: the page's own (--bs-primary, .btn-primary…)
        'button'    => env('BUGHUB_WIDGET_BUTTON', true),   // render the report button; false when the layout has its own [data-bughub-open]
    ],

    /*
     | The in-project page «بلاغات الاختبار»: this project's reports from the hub (list, detail, reply, status).
     | Off by default. The project may also switch it with BugHub::pageEnabledUsing(fn () => …) (a dashboard setting).
     */
    'page' => [
        'enabled'    => env('BUGHUB_PAGE', false),
        'ability'    => null,                  // a Gate ability required of the signed-in user, e.g. 'view-bughub'
        'auto_register' => true,               // false: the project calls BugHub::pageRoutes() inside its own admin group
        'prefix'     => 'bughub-reports',
        'middleware' => ['web', 'auth'],
        'name'       => 'bughub.',             // route names: bughub.index, bughub.show, bughub.reply, bughub.status
        'layout'     => 'bughub::layout',      // the host's admin layout view
        'section'    => 'content',             // the section of that layout that holds the page
        'route_actions' => [],                 // per route key (index, show, reply, status): extra route action keys (title, icon, type…)
        'parts'      => [],   // extra part filter options; this project's parts come from the hub (cached by meta_ttl seconds)
        'meta_ttl'   => 300,
        'per_page'   => 50,
        'poll_seconds' => 0,
    ],
];
