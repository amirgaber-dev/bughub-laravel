<?php

namespace AmirGaberDev\BugHub\Support;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Models\RequestLog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Collects what happens during one request (its queries when it carries a trace id, the exceptions reported) and
 * stores it in the request log. One recorder is current at a time: the event listeners feed it.
 */
class RequestRecorder
{
    public const BODY_BYTES = 4096;

    private static ?self $current = null;

    private float $start;

    private array $queries = [];

    private array $exceptions = [];

    private array $seen = [];

    private bool $finished = false;

    /** @param bool $page a page view without a trace id: it goes into the log only when it fails */
    private function __construct(public ?string $traceId, public readonly bool $page = false)
    {
        $this->start = microtime(true);
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public static function begin(?string $traceId, bool $page = false): self
    {
        return self::$current = new self($traceId, $page);
    }

    /** Whether the request ended in an error: one was reported, or the answer is a 5xx. */
    public function failed(?int $status): bool
    {
        return $this->exceptions !== [] || (int) $status >= 500;
    }

    /** The request's trace id; a page that failed gets one here, so a report of it can name it. */
    public function assignTrace(): string
    {
        return $this->traceId ??= 'page.' . bin2hex(random_bytes(8));
    }

    /** The trace id of a header value: [A-Za-z0-9._-] only, at most 80 characters. */
    public static function cleanTraceId(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $id = substr(preg_replace('/[^A-Za-z0-9._-]/', '', $value), 0, 80);

        return $id === '' ? null : $id;
    }

    /* ---------------------------------------------------------------------------------------- feeding */

    public function query(QueryExecuted $e): void
    {
        if ($this->traceId === null || count($this->queries) >= 100) {
            return;
        }
        $this->queries[] = [
            'sql'        => self::sql($e->sql),
            'bindings'   => self::bindings($e->sql, $e->bindings),
            'time_ms'    => round((float) $e->time, 2),
            'connection' => $e->connectionName,
        ];
    }

    public function logged(MessageLogged $e): void
    {
        $x = $e->context['exception'] ?? null;
        if ($x instanceof Throwable) {
            $this->exception($x);
        }
    }

    public function exception(Throwable $x): void
    {
        if (isset($this->seen[spl_object_id($x)]) || count($this->exceptions) >= 5) {
            return;
        }
        $this->seen[spl_object_id($x)] = true;
        $this->exceptions[] = self::describe($x);

        if ($this->traceId !== null || $this->page) {
            for ($q = $x; $q; $q = $q->getPrevious()) {
                if ($q instanceof QueryException) {
                    $this->queries[] = [
                        'sql'   => self::sql($q->getSql()),
                        'error' => self::message($q),
                    ];
                    break;
                }
            }
        }
    }

    /* ---------------------------------------------------------------------------------------- finishing */

    /** Stores the request when it has a trace id or an authenticated account. Never throws. */
    public function finish(Request $request, ?Response $response): void
    {
        self::$current = null;
        if ($this->finished || ($this->page && ! $this->failed($response?->getStatusCode()))) {
            return;
        }
        $this->finished = true;
        try {
            $account = $this->account($request);
            if ($this->traceId === null && ! $account) {
                return;
            }
            $cfg = (array) config('bughub.request_log');
            // a `code` sent to a sign-in or one-time-code endpoint is a secret; in what the server answers it never is
            $auth = Sanitizer::isAuthPath($request->path());
            RequestLog::create([
                'trace_id'      => $this->traceId,
                'account_type'  => $account?->type,
                'account_id'    => $account ? (string) $account->id : null,
                'method'        => mb_substr($request->method(), 0, 10),
                'path'          => Sanitizer::clean(mb_substr($request->getRequestUri(), 0, 1000), null, $auth),
                'status'        => $response?->getStatusCode(),
                'duration_ms'   => (int) round((microtime(true) - $this->start) * 1000),
                'request_body'  => self::requestBody($request, $auth),
                // a page's is its HTML: the error page, it says less than the exception
                'response_body' => $response && ! $this->page ? self::responseBody($response) : null,
                'queries'       => $this->queries ?: null,
                'exceptions'    => $this->exceptions ?: null,
                'created_at'    => now(),
            ]);
            if ($account) {
                $this->trim($account, (int) ($cfg['keep'] ?? 50));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function account(Request $request): ?Account
    {
        try {
            $user = $request->user();

            $account = $user ? BugHub::resolver()?->identify($user) : null;

            // a dashboard page: its admin, as the widget names them in a report
            return $account ?? ($this->page ? BugHub::adminAccount() : null);
        } catch (Throwable) {
            return null;
        }
    }

    /** Only the last `keep` rows of an account stay. */
    private function trim(Account $account, int $keep): void
    {
        $old = RequestLog::where('account_type', $account->type)->where('account_id', (string) $account->id)
            ->orderByDesc('id')->skip($keep)->take(500)->pluck('id');
        if ($old->isNotEmpty()) {
            RequestLog::whereIn('id', $old->all())->delete();
        }
    }

    /* ---------------------------------------------------------------------------------------- formatting */

    public static function requestBody(Request $request, bool $auth = true): ?string
    {
        $type = strtolower((string) $request->header('Content-Type'));
        if (str_contains($type, 'multipart/') || $request->allFiles()) {
            return '<binary ' . (int) $request->header('Content-Length', strlen($request->getContent())) . ' bytes>';
        }
        $raw = $request->getContent();
        if ($raw === '' && in_array($request->method(), ['GET', 'HEAD', 'DELETE'], true)) {
            return null;
        }
        if ($raw === '' || str_contains($type, 'x-www-form-urlencoded')) {
            $data = $request->post();

            return $data ? self::body(json_encode(Sanitizer::clean($data, null, $auth), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), false) : null;
        }

        return self::bodyOf($raw, $type, $auth);
    }

    public static function responseBody(Response $response): ?string
    {
        if ($response instanceof BinaryFileResponse) {
            return '<binary ' . (int) @filesize($response->getFile()->getPathname()) . ' bytes>';
        }
        if ($response instanceof StreamedResponse) {
            return '<streamed response>';
        }
        $content = (string) $response->getContent();
        if ($content === '') {
            return null;
        }

        return self::bodyOf($content, strtolower((string) $response->headers->get('Content-Type')), false);
    }

    private static function bodyOf(string $raw, string $type, bool $auth): ?string
    {
        $text = $type === '' || preg_match('#json|text/|xml|javascript|x-www-form-urlencoded#', $type);
        if (! $text || ! mb_check_encoding($raw, 'UTF-8')) {
            return '<binary ' . strlen($raw) . ' bytes>';
        }
        $decoded = json_decode($raw, true);
        if ($decoded === []) {
            return null;
        }
        if (is_array($decoded)) {
            return self::body(json_encode(Sanitizer::clean($decoded, null, $auth), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), false);
        }

        return self::body($raw, true, $auth);
    }

    /** @param bool $clean run the text through the string sanitizer (not for JSON that was cleaned by key already) */
    private static function body(string|false $text, bool $clean = true, bool $auth = true): string
    {
        return mb_strcut($clean ? (string) Sanitizer::clean((string) $text, null, $auth) : (string) $text, 0, self::BODY_BYTES, 'UTF-8');
    }

    /** The SQL text: a secret column compared with a literal loses the literal (placeholders stay as they are). */
    public static function sql(string $sql): string
    {
        $keys = implode('|', array_map('preg_quote', Sanitizer::SECRET_KEYS));

        return mb_substr((string) preg_replace('/((?:' . $keys . ')[`"\]]?\s*(?:=|like)\s*)(\'(?:[^\']|\'\')*\'|"[^"]*")/i', "$1'[removed]'", $sql), 0, 2000);
    }

    /** Bindings of a query: a secret column's value goes, long strings are cut to 200. */
    public static function bindings(string $sql, array $bindings): array
    {
        $names = self::placeholderColumns($sql);
        $out = [];
        foreach (array_values($bindings) as $i => $value) {
            $column = $names[$i] ?? null;
            if ($column !== null && (in_array($column, Sanitizer::SECRET_KEYS, true) || preg_match('/password|token|secret/', $column))) {
                $out[] = '[removed]';

                continue;
            }
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            } elseif (is_string($value)) {
                $value = mb_check_encoding($value, 'UTF-8') ? mb_substr((string) Sanitizer::clean($value), 0, 200) : '<binary ' . strlen($value) . ' bytes>';
            } elseif (! is_scalar($value) && $value !== null) {
                $value = '<' . get_debug_type($value) . '>';
            }
            $out[] = $value;
        }

        return $out;
    }

    /** @return array<int, string> placeholder position => the lowercase column it is compared with, assigned or inserted into */
    private static function placeholderColumns(string $sql): array
    {
        $map = [];
        // `col = ?`, `col like ?`, `col in (?, ?)`, `set col = ?`
        if (preg_match_all('/[`"\[]?([A-Za-z0-9_]+)[`"\]]?\s*(?:=|<>|!=|<=|>=|<|>|not\s+like|like|not\s+in|in)\s*\(?\s*\?/i', $sql, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $k => [$text, $offset]) {
                $index = substr_count($sql, '?', 0, $offset);
                $name = strtolower($m[1][$k][0]);
                $map[$index] = $name;
                // `in (?, ?, ?)`: the rest of the list is the same column
                $rest = substr($sql, $offset + strlen($text));
                if (preg_match('/\bin\s*\(\s*\?$/i', $text) && preg_match('/^((?:\s*,\s*\?)*)/', $rest, $list)) {
                    for ($j = 1, $n = substr_count($list[1], '?'); $j <= $n; $j++) {
                        $map[$index + $j] = $name;
                    }
                }
            }
        }
        // `insert into t (a, b) values (?, ?), (?, ?)`
        if (preg_match('/insert\s+(?:ignore\s+)?into\s+\S+\s*\(([^)]*)\)\s*values\s*(.*)$/is', $sql, $m, PREG_OFFSET_CAPTURE)) {
            $cols = array_map(fn ($c) => strtolower(trim($c, " `\"[]")), explode(',', $m[1][0]));
            $start = substr_count($sql, '?', 0, $m[2][1]);
            $n = substr_count($m[2][0], '?');
            for ($i = 0; $i < $n; $i++) {
                $map[$start + $i] = $cols[$i % max(1, count($cols))];
            }
        }

        return $map;
    }

    public static function describe(Throwable $x): array
    {
        $trace = [];
        foreach (array_slice($x->getTrace(), 0, 40) as $f) {
            $fn = ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? '');
            $trace[] = self::source($f['file'] ?? '[internal]') . (isset($f['line']) ? ':' . $f['line'] : '') . ' ' . $fn;
        }

        return [
            'class'   => get_class($x),
            'message' => self::message($x),
            'file'    => self::source($x->getFile()),
            'line'    => $x->getLine(),
            'trace'   => $trace,
        ];
    }

    /** An exception's message. A failed query's carries its SQL with the values in it: only what the database said stays. */
    public static function message(Throwable $x): string
    {
        $text = $x->getMessage();
        for ($q = $x; $q; $q = $q->getPrevious()) {
            if ($q instanceof QueryException && ($said = $q->getPrevious()?->getMessage())) {
                $text = str_replace($q->getMessage(), $said, $text);
            }
        }

        return (string) Sanitizer::clean(mb_substr(mb_scrub($text, 'UTF-8'), 0, 1000));
    }

    /** The failed query behind an exception. */
    public static function queryError(Throwable $x): ?QueryException
    {
        for ($q = $x; $q; $q = $q->getPrevious()) {
            if ($q instanceof QueryException) {
                return $q;
            }
        }

        return null;
    }

    /** A view wraps what went wrong in it: the exception inside. */
    public static function root(Throwable $x): Throwable
    {
        while (preg_match('/(^|\\\\)ViewException(WithSolution)?$/', get_class($x)) && $x->getPrevious()) {
            $x = $x->getPrevious();
        }

        return $x;
    }

    /**
     * Where in the app's own code it happened: the first place that is not a package's.
     *
     * @return array{0: ?string, 1: ?int}
     */
    public static function appFrame(Throwable $thrown, Throwable $root): array
    {
        // the wrapper of a view's exception (Ignition's) already names the Blade file and its line
        if (str_ends_with($thrown->getFile(), '.blade.php')) {
            return [self::path($thrown->getFile()), $thrown->getLine()];
        }
        foreach ([['file' => $root->getFile(), 'line' => $root->getLine()], ...$root->getTrace()] as $f) {
            $file = isset($f['file']) ? self::source($f['file']) : '';
            if ($file !== '' && $file[0] !== '/' && ! str_contains($file, ':\\') && ! preg_match('#^(vendor/|storage/framework/|public/index\.php$|artisan$|server\.php$|bootstrap/)#', $file)) {
                return [$file, $f['line'] ?? null];
            }
        }

        return [null, null];
    }

    /** The file as the app's code knows it: relative, and a compiled view as its Blade file. */
    private static function source(string $file): string
    {
        static $views = [];
        if (str_ends_with($file, '.php') && str_contains($file, '/views/') && preg_match('#/[0-9a-f]{32,}\.php$#', $file)) {
            $views[$file] ??= preg_match('#/\*\*PATH (.+?) ENDPATH\*\*/#', (string) @file_get_contents($file), $m) ? $m[1] : $file;
            $file = $views[$file];
        }

        return self::path($file);
    }

    private static function path(string $file): string
    {
        $base = rtrim(base_path(), '/') . '/';

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
    }
}
