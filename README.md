# amirgaber-dev/bughub-laravel

[العربية](README.ar.md)

The Laravel agent of BugHub (a central bug-report platform). One package for every Laravel project:

- **Signed routes** `POST /bughub/enrich` and `POST /bughub/notify` (HMAC `ts.body` with the server key, ±300 s, answers signed too).
- **Enrichment**: server log lines for the account and its ids, `happened_ago`, account state, push log, the other party, and the project's snapshots.
- **Push log** table written by `BugHub::logPush()` and by a `NotificationSent/Failed` listener, pruned after 3 days.
- **`php artisan bughub:deployed`** for the end of `deploy.sh`: sends the commits since the last deployed sha to the hub.
- **`<x-bughub::widget />`** for the admin layout: the report button, identity signed server-side.
- **«بلاغات الاختبار» page**: this project's reports read from the hub (list, detail, reply, status). Off by default.

Supports Laravel 9, 10, 11, 12 (PHP ≥ 8.0).

## Install

```bash
composer config repositories.bughub vcs https://github.com/amirgaber-dev/bughub-laravel   # until it is on Packagist
composer require amirgaber-dev/bughub-laravel
php artisan bughub:install                    # publishes the config, checks the env keys, prints what to add
php artisan migrate                           # bughub_push_log
```

`bughub:install` is safe to run again (`--force` overwrites the published config, `--skip-publish` only prints).

`.env`:

```
BUGHUB_URL=https://hub.example.com
BUGHUB_PROJECT=my-project          # the project's slug in the hub
BUGHUB_SERVER_KEY=…                 # the project's server key (hub › project › keys)
```

## The project's hooks (`config/bughub.php`)

| Key | Contract | What it does |
| --- | --- | --- |
| `account_resolver` | `Contracts\AccountResolver` | phone → `Account` (reporter and other party), model → `Account` for the push log |
| `context_providers` | `Contracts\ContextProvider[]` | the project's snapshots (a trip, an order…); `$context->addLogId('trip', 12)` widens the log search |
| `push_sender` | `Contracts\PushSender` | sends the tester the hub's reply/status as a push |

Each `Account` carries `type`, `id`, `name`, `phone` and a free `state` array (shown as `reporter_state`). Phones are masked before leaving the server; secrets (`password`, `token`, `authorization`…) are stripped from everything.

If the project already logs its pushes itself, call `BugHub::logPush($account, $type, $platform, 'sent'|'failed', $httpCode, $error)` from there and set `push_log.listen_notifications` to `false`.

## Deploys

```bash
php artisan bughub:deployed        # at the end of deploy.sh; never fails the deploy
```

The last deployed sha is kept in `storage/app/bughub/last-deployed-sha`; a failed call is retried with the same range next time. The part (`bughub.deploy.part`, default `backend`) must be in `deploy` mode in the hub.

## Widget

```blade
<x-bughub::widget />
```

Shows nothing unless a signed-in admin is found (guard `bughub.widget.guard`, or `BugHub::identityUsing(fn () => [...])`). Turn it off with `BUGHUB_WIDGET=false` or `BugHub::showWidgetUsing(fn () => …)`.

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
