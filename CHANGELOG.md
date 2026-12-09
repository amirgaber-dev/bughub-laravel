# Changelog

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
