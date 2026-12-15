# Changelog

## 0.3.2

- **`BUGHUB_WIDGET_FLOATING`** in `.env` drives the floating button and says more than the tag: `true` floats it wherever the
  tag is (and no button is left where the tag is), `false` puts it where the tag is; unset, the tag decides.
- `BUGHUB_WIDGET_BUTTON`, `BUGHUB_WIDGET_LABEL` and `BUGHUB_WIDGET_PRIMARY` too.
- `bughub:setup` turns those four into their `env()` form in a config published before, each with the value it had
  (`'floating' => false`, the old default, becomes unset: run it after updating, or that line wins over `<x-bughub::widget floating />`).
- The error page has its own button and no floating one beside it.

## 0.3.1

- **`<x-bughub::widget floating />`**: the SDK's draggable floating button in place of the one where the tag is, for a tag
  before `</body>`, where a button in the page's flow ended under the layout and nobody saw it.
- `bughub:setup` puts that tag, and turns the plain one it left right before `</body>` into it. A tag in a header stays.

## 0.3.0

- **`php artisan bughub:setup`** writes the project's BugHub files from its server card in the hub: `app/BugHub/Accounts.php`,
  `account_resolver`, the parts and `widget.guard` in `config/bughub.php`, and `<x-bughub::widget />` before `</body>` in the
  dashboard's layout. Then it compares each account type with its model. A file or a value of your own is shown and asked
  about first (`--force` does not ask); a second run changes nothing. It needs a hub that answers `GET /api/server/v1/setup`.
- `bughub:deployed` sends the resolver's account map (`map()`: word => model, and whether the class exists).
- `bughub:install` ends with what to run next.

## 0.2.0
- **One list of secrets' names, every library's** (`Support\Secrets`, the hub's too): a PIN, a CVV, a card's number and the
  codes that sign in are removed as passwords and tokens are, a number as well as a text, however deep, in bodies, forms,
  texts, addresses and a query's values. A validation error's sentences and an error's code (`code: 500`) stay.
  `Sanitizer::SECRET_KEYS` is gone: ask `Secrets::isSecret($name)`.
- **The report button shows only in a browser a tester activated** from their invite in the hub (its link or QR), no longer
  to every signed-in admin; the same on error pages. The signed identity of the admin still goes with the report.
- A reply can reach the devices a tester activated, with nobody signed in: a push sender that also implements
  `Contracts\DevicePushSender`.
- **Automatic errors**: every exception the app reports (what Laravel logs as unexpected) goes to the hub by itself, from
  pages, the API, queue jobs, commands and the scheduler: class, message, place in the app's code (a view by its Blade
  file), 40 frames, the request, the account, the failed query, the commit. After the response, capped, secrets removed;
  the agent's own failures and the app's test suite send nothing. `bughub.exceptions` / `BUGHUB_EXCEPTIONS=false`.
- A page that fails is in the request log even without a trace id, so a report sent after it carries what happened.
- HTML 5xx pages (Laravel's debug page or the app's own) get the report button, for the signed-in admins who have the
  widget. The report sent from there carries that exact exception.
- A failed query's message in the request log no longer carries the SQL with its values (the SQL is there, cleaned).
- The widget tells the SDK the page's Blade file (`view`: the first view the request makes), so a report, and the part of
  the page a tester points at, name it.
- The enrichment's `server_requests` by account and time end at the report (`created_at`, not the moment of the
  enrichment) and keep only the report's app run (`install.run` of its trace ids) or requests with no trace.
- The enrichment's `pushes` are the report's app run: those sent from 10 minutes before `app_started_at` to the
  report (`created_at`), at most 20, plus the push ids the report names; not the account's last 20 of any age. An
  older hub that sends no run start gets the hour before the report.

- CORS: `X-BugHub-Trace` is added to `cors.allowed_headers` when that list is not `['*']`, so a front end on another
  origin (Nuxt, Next.js, Vue) may send it (`bughub.trace.cors`).
- The widget under a CSP nonce (`Vite::useCspNonce()`): the nonce on its `<style>` and `<script>` tags, no `style`
  attribute, and `nonce`/`strict_csp` for the SDK. It loads bughub-web v0.2.0 by default.

- The request log removes `code` only from what is sent to sign-in and one-time-code paths; a response's `code`
  (a 422 field, an error code) stays, since that is what a fix needs.

- `<x-bughub::widget />` loads the web SDK (amirgaber-dev/bughub-web) instead of the hub's placeholder script:
  the jsDelivr build of bughub-web by default, overridable with `bughub.widget.script` /
  `BUGHUB_WIDGET_SCRIPT` (a full URL or a path on the hub).
- The signed identity carries the admin's `type` (`admin` by default) and the widget passes the language, the part
  and variant (`dashboard`), and the new options `floating`, `primary` and `button`.
- The button hides itself when the hub says the admin may not report, and shows the number of drafts and queued
  reports.
- An identity without an `id` shows nothing.
- What an AI needs to find the code goes to the SDK: the commit the server runs (`bughub.widget.commit`, else the
  last `bughub:deployed` sha, else the checkout's HEAD, worktrees included), and the page's route name, controller
  action and the controller's file, which name the report's screen. `bughub.widget.version` and
  `bughub.widget.trace_urls` (API origins on other hosts that get the `X-BugHub-Trace` header) are passed when set.
- Needs a hub that accepts the signed identity on its app API (`X-BugHub-Identity`).
- AI evidence: middleware `bughub.trace` (pushed onto the `api` group, and as `bughub.trace:traced` onto `web` for a dashboard's traced calls, unless `bughub.trace.auto` is `false`) reads
  `X-BugHub-Trace`, adds `bughub_trace` to the log context and records the request in the new `bughub_requests` table
  (`bughub.request_log.*`: last 50 per account, 3 days, bodies sanitized to 4 KB; `bughub:prune-requests`, scheduled).
- Traced requests also keep up to 100 SQL queries (bindings sanitized) and failed queries; every exception reported
  during a recorded request is attached in full (first 40 frames).
- Enrichment accepts `trace_ids` (≤ 50) and `push_ids` (≤ 30) and answers `server_requests` and `server_log_entries`
  (whole log entries with `trace_id` and a stack trace cut to 40 frames); `server_logs` keeps its shape (stack traces cut
  to 40 frames too).
- `BugHub::newPushId()`; `BugHub::logPush()` takes a `$pushId`, stores it (new nullable `push_id` column) and returns it;
  `recentPushes()` carries `push_id`. Run `php artisan migrate`.

## 0.1.0

First public release.

- Signed hub routes `POST /bughub/enrich` and `POST /bughub/notify` (HMAC, ±300 s).
- Report enrichment: server log lines, account state, push log, project snapshots via `ContextProvider`.
- Push log table, `NotificationSent/Failed` listener, `bughub:prune-pushes`.
- `bughub:deployed` command for deploy scripts.
- `<x-bughub::widget />` report button.
- In-project reports page (list, detail, reply, status) with light and dark themes, scoped under `.bh`.
- `bughub:install` setup helper.
- Laravel 9, 10, 11, 12; PHP 8.0+.
