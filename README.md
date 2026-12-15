# amirgaber-dev/bughub-laravel

[العربية](README.ar.md)

The Laravel agent of BugHub (a central bug-report platform). One package for every Laravel project:

- **Signed routes** `POST /bughub/enrich` and `POST /bughub/notify` (HMAC `ts.body` with the server key, ±300 s, answers signed too).
- **Enrichment**: server log lines for the account and its ids, `happened_ago`, account state, push log, the other party, and the project's snapshots.
- **AI evidence**: the `bughub.trace` middleware, a per-account request log with SQL and exceptions of traced requests, push ids.
- **Push log** table written by `BugHub::logPush()` and by a `NotificationSent/Failed` listener, pruned after 3 days.
- **`php artisan bughub:setup`** writes `app/BugHub/Accounts.php`, the config values and the widget's line from the project's server card in the hub, then checks that the accounts match.
- **`php artisan bughub:deployed`** for the end of `deploy.sh`: sends the commits since the last deployed sha to the hub. When the account resolver has a public `map()` (word => model, as the hub's setup card writes `Accounts.php`), it sends that map too, with whether each class exists: the hub's «ربط الحسابات» compares it with the project's types and the words the apps send.
- **`<x-bughub::widget />`** for the admin layout: the report button, identity signed server-side.
- **«بلاغات الاختبار» page**: this project's reports read from the hub (list, detail, reply, status). Off by default.

Supports Laravel 9, 10, 11, 12 (PHP ≥ 8.0).

## Install

```bash
composer config repositories.bughub vcs https://github.com/amirgaber-dev/bughub-laravel   # until it is on Packagist
composer require amirgaber-dev/bughub-laravel:^0.3
php artisan bughub:install                    # publishes the config, checks the env keys, prints what to add
php artisan migrate                           # bughub_push_log, bughub_requests
```

`bughub:install` is safe to run again (`--force` overwrites the published config, `--skip-publish` only prints).

`.env`:

```
BUGHUB_URL=https://hub.example.com
BUGHUB_PROJECT=my-project          # the project's slug in the hub
BUGHUB_SERVER_KEY=…                 # the project's server key (hub › project › keys)
BUGHUB_WIDGET_FLOATING=true         # a dashboard: its report button floats
```

Then let the hub's card fill in the rest (save it first: hub › Start here › the server's card › «Edit the setup»):

```bash
php artisan bughub:setup
```

It writes `app/BugHub/Accounts.php`, sets `account_resolver`, the parts and `widget.guard` in `config/bughub.php`, puts
`<x-bughub::widget floating />` before `</body>` in the dashboard's layout, and compares each account type with its model. A file
or a value of your own is shown to you before it is replaced (`--force` does not ask). Run it again when the card changes:
what is right already stays as it is. The hub sends values only; the code is written by the package.

## The project's hooks (`config/bughub.php`)

| Key | Contract | What it does |
| --- | --- | --- |
| `account_resolver` | `Contracts\AccountResolver` | phone → `Account` (reporter and other party), model → `Account` for the push log |
| `context_providers` | `Contracts\ContextProvider[]` | the project's snapshots (a trip, an order…); `$context->addLogId('trip', 12)` widens the log search |
| `push_sender` | `Contracts\PushSender` | sends the tester the hub's reply/status as a push; with `Contracts\DevicePushSender` too, to the devices they activated, with nobody signed in |

Each `Account` carries `type`, `id`, `name`, `phone` and a free `state` array (shown as `reporter_state`). Phones are masked before leaving the server; secrets (`password`, `token`, `authorization`, `pin`, `cvv`, `card_number`…) are stripped from everything.

If the project already logs its pushes itself, call `BugHub::logPush($account, $type, $platform, 'sent'|'failed', $httpCode, $error)` from there and set `push_log.listen_notifications` to `false`.

## Evidence for AI: trace, request log, push ids

The apps send `X-BugHub-Trace: <install-id>.<n>` with every request. The `bughub.trace` middleware (pushed onto the `api` group automatically; set `bughub.trace.auto` to `false` to add it to your own routes) reads it (at most 80 characters of `A-Za-z0-9._-`), puts it in the log context (`Log::withContext(['bughub_trace' => …])`, so every log line of the request carries it) and records the request in `bughub_requests` (run `php artisan migrate`):

- a request is recorded when it carries a trace id or an authenticated account (the `AccountResolver`'s `identify()` of `$request->user()`);
- method, path with query, status, duration, request and response bodies (secrets removed by the same keys as everywhere, except that `code` is removed only from what is sent to a sign-in or one-time-code path (`otp`, `verify`, `login`, `auth`…): in responses and other requests it is a validation field or an error code; each at most 4 KB, multipart and binary bodies become `<binary N bytes>`);
- for requests **with a trace id**: up to 100 queries (`sql`, `bindings` with secrets as `[removed]` and strings cut to 200, `time_ms`, `connection`) and failed queries (`sql`, `error`);
- every exception reported during the request: `class`, `message`, `file`, `line` and the first 40 frames of `trace` as `file:line function`;
- the last 50 rows per account stay; rows older than 3 days are pruned by `bughub:prune-requests` (scheduled daily).

| Key (`bughub.request_log.*`) | Default | |
| --- | --- | --- |
| `enabled` | `true` | Off: nothing is recorded and the middleware does nothing. |
| `table`, `connection` | `bughub_requests`, `null` | |
| `keep` | `50` | Rows kept per account. |
| `days` | `3` | Older rows are pruned. |
| `schedule` | `true` | Schedule `bughub:prune-requests` daily. |

`bughub.trace.auto` (default `true`) pushes the middleware onto the `api` group, and `bughub.trace.web` (default `true`) onto the `web` group as `bughub.trace:traced`: a dashboard page's own calls that carry a trace id (the web SDK adds one) are recorded, and pages that fail (they get a trace id of their own), never plain page views.

Enrichment returns these rows as `server_requests` (by the report's `trace_ids`, then the reporter's rows inside the report's time window; at most 50, oldest first), and the log lines as whole entries in `server_log_entries` (`at`, `level`, `message`, `context`, `stack_trace` cut to 40 frames, `trace_id`); `server_logs` stays the same text.

**Push ids.** Let the apps tell which push they received:

```php
$id = BugHub::newPushId();                                   // a ULID
$data['bughub_push_id'] = $id;                               // in the push data
// … send …
BugHub::logPush($account, $type, $platform, 'sent', 200, null, $id);   // returns the push id (a new one when none is given)
```

`recentPushes()` (the `pushes` of the enrichment) carries `push_id`. For a report it returns the pushes of its app run: from 10 minutes before the launch (`app_started_at`) to the report, at most 20, plus the push ids the report names. Run `php artisan migrate` for the new `push_id` column.

**A front end on another origin (CORS).** A Nuxt, Next.js or Vue app on another origin sends `X-BugHub-Trace` with its
API calls, and the browser asks first (preflight). The agent adds `X-BugHub-Trace` to `cors.allowed_headers` by
itself when that list is not `['*']` (Laravel's default `['*']` already allows it); `bughub.trace.cors = false` turns
this off. Without the agent the line in `config/cors.php` is:

```php
'allowed_headers' => ['Content-Type', 'Accept', 'Authorization', 'X-BugHub-Trace'],
```

## Automatic errors

Every exception the app reports (what Laravel logs as unexpected: not a 404, a validation error or a missing sign-in)
goes to the hub by itself, from pages, the API, queue jobs, commands and the scheduler. It becomes one report per class,
place in the code and route; a repeat only adds to its count, and reopens it when it was fixed.

What is sent: the class, the message, the place in the app's own code (a view by its Blade file), the first 40 frames
and the previous exceptions; the request (method, path, route, controller, body); the account's type and id, its phone
masked; the failed query; the job, command or scheduled task; the commit and the trace id. Secrets are removed first.

It goes after the response (a job or a command: at once), in `timeout` seconds at most, `per_minute` times a minute at
most; while the hub is down nothing is tried for a minute. The agent's own failures and the app's test suite send nothing.
`BUGHUB_EXCEPTIONS=false` turns it off here; the project's page in the hub has its own switch. `bughub.exceptions.ignore`
lists classes that never go.

An HTML 5xx page (Laravel's debug page or your own) gets the report button, for a signed-in admin in a
tester's browser; a report sent from there carries that exact exception. An API's answer and a guest's page stay as they are.

## Deploys

```bash
php artisan bughub:deployed        # at the end of deploy.sh; never fails the deploy
```

The last deployed sha is kept in `storage/app/bughub/last-deployed-sha`; a failed call is retried with the same range next time. The part (`bughub.deploy.part`, default `backend`) must be in `deploy` mode in the hub.

## Widget

```blade
{{-- before </body>: a floating button --}}
<x-bughub::widget floating />

{{-- or inside your header: the button, right there --}}
<x-bughub::widget />
```

One of the two. The plain tag renders its button where it stands, so before `</body>` it would end under the page.
`BUGHUB_WIDGET_FLOATING` in `.env` says more than the tag: `true` floats the button wherever the tag is, `false` puts it
where the tag is. A config published before 0.3.2 has `'floating' => false`: `bughub:setup` turns it into the `env()` form.

Shows nothing unless a signed-in admin is found (guard `bughub.widget.guard`, or `BugHub::identityUsing(fn () => [...])`, which must return an `id`). Turn it off with `BUGHUB_WIDGET=false` or `BugHub::showWidgetUsing(fn () => …)`.

**The button shows only in a browser a tester activated** (the hub › Testers › the tester's invite link or QR); every other admin sees nothing, and the SDK does nothing for them. Add the dashboard to the project's «Apps and sites» in the hub so the invite lists it. The report is the tester's, and still says which admin was signed in.

It renders the report button and loads the web SDK ([bughub-web](https://github.com/amirgaber-dev/bughub-web)) with the admin's identity **signed here with the server key**: the page carries no app key, and the hub knows who reports. The SDK records the page's errors, failed requests with their responses, the steps (page changes, clicks) and, when asked, a screenshot, and offers the draft drawer, screen recording, pasting images and «My reports».

| `bughub.widget.*` | Default | |
| --- | --- | --- |
| `script` | `https://cdn.jsdelivr.net/gh/amirgaber-dev/bughub-web@v0.2.0/dist/bughub.iife.js` (`BUGHUB_WIDGET_SCRIPT`) | A full URL, or a path on the hub. |
| `part` / `variant` | `dashboard` / `dashboard` | The part a report starts with (the tester may change it), and the `app` sent. |
| `floating` | none: as the tag says (`BUGHUB_WIDGET_FLOATING`) | `true`: the SDK's draggable button, and none where the tag is. `false`: the one where the tag is. |
| `label` | «Report a problem», translated (`BUGHUB_WIDGET_LABEL`) | What the button says. |
| `primary` | the page's (`BUGHUB_WIDGET_PRIMARY`) | The SDK's colour (default: `--bs-primary`, `.btn-primary`…). |
| `button` | `true` (`BUGHUB_WIDGET_BUTTON`) | `false` when the layout has its own `[data-bughub-open]` element. |
| `commit` | the last `bughub:deployed` sha, else the checkout's HEAD | The commit the server runs, so an AI reads the same code. |
| `version` | none | The version shown in the report. |
| `trace_urls` | none | API origins on other hosts whose requests get `X-BugHub-Trace` (the page's own origin always does); their CORS must allow the header. |

Each report also names the page's code: its route name, the controller action and the controller's file (`HomeController@dashboard (admin.dashboard)`).

**A strict Content-Security-Policy.** With `Vite::useCspNonce()` (Laravel's CSP nonce) the widget puts the nonce on
its `<style>` and `<script>` tags, has no `style` attribute, and tells the SDK to work without any inline style
(`strict_csp`). The policy needs the hub in `connect-src`, `img-src` and `media-src`, `data:`/`blob:` in `img-src`,
and the SDK's host (jsDelivr by default) in `script-src`; see the web SDK's README, «Strict Content-Security-Policy».

The hub must know the project's server key (the same `BUGHUB_SERVER_KEY`); a signature is valid for the hub's `BUGHUB_IDENTITY_TTL` (12 hours by default).

## The page

Off by default (`BUGHUB_PAGE=true` or `BugHub::pageEnabledUsing(fn () => SiteSetting::…)`). Who may open it: a Gate ability (`page.ability`) and/or `BugHub::authorizePageUsing(fn ($request) => …)`.

Default routes live at `/bughub-reports` (`bughub.index|show|reply|status`) with `page.middleware`, rendered in `page.layout` / `page.section`. A project with its own admin group and permission registry sets `'auto_register' => false` and calls inside its group:

```php
BugHub::pageRoutes(['prefix' => 'bughub-reports']);   // action keys per route: config page.route_actions
```

## Tests

```bash
./scripts/test-matrix.sh     # Laravel 9 (testbench 7) and Laravel 12 (testbench 10)
```

## License

MIT. See [LICENSE](LICENSE).
