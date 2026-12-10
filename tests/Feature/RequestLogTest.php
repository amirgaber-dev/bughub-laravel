<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Models\PushLog;
use AmirGaberDev\BugHub\Models\RequestLog;
use AmirGaberDev\BugHub\Support\Sanitizer;
use AmirGaberDev\BugHub\Support\Account;
use AmirGaberDev\BugHub\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

class RequestLogTest extends TestCase
{
    private string $dir;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $this->dir = sys_get_temp_dir() . '/bughub-test-logs';
        @mkdir($this->dir, 0775, true);
        $app['config']->set('logging.default', 'single');
        $app['config']->set('logging.channels.single.path', $this->dir . '/laravel-' . date('Y-m-d') . '.log');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/bughub-test-logs';
        @mkdir($this->dir, 0775, true);
        array_map('unlink', glob($this->dir . '/*'));
        // the test kernel replaces the router's groups when it is first made (an app's kernel is made before the providers boot)
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $this->app['router']->pushMiddlewareToGroup('api', 'bughub.trace');
        Route::middleware('api')->prefix('api')->group(function () {
            Route::post('echo', fn () => response()->json(['ok' => true, 'token' => 'abc123', 'name' => 'Sara']));
            Route::get('big', fn () => response()->json(['text' => str_repeat('é', 6000)]));
            Route::get('file', fn () => response(random_bytes(50), 200, ['Content-Type' => 'application/octet-stream']));
            Route::get('queries', function () {
                DB::select('select * from bughub_push_log where account_id = ? and error like ?', ['7', str_repeat('x', 500)]);
                DB::table('bughub_push_log')->insert(['account_type' => 'user', 'account_id' => '1', 'result' => 'sent', 'error' => 'password-reset']);
                DB::table('bughub_push_log')->where('account_id', '1')->where('result', 'a')->get();

                return 'done';
            });
            Route::get('broken', fn () => DB::select('select * from no_such_table where password = ?', ['hunter2']));
            Route::get('boom', function () {
                Log::info('hello from the request');

                throw new \DomainException('bad thing happened');
            });
            Route::get('plain', fn () => 'plain');
            // a coupon: `code` is data, and the 422 says which field failed
            Route::post('coupons', fn () => response()->json(['message' => 'The code field is invalid.', 'errors' => ['code' => ['The code field is invalid.']], 'code' => 'COUPON_EXPIRED'], 422));
            // a one-time code to sign in: what is sent is a secret, what the server answers is not
            Route::post('auth/verify-otp', fn () => response()->json(['message' => 'Wrong code', 'code' => 'OTP_INVALID'], 422));
        });
        // a dashboard page's own calls (the web SDK traces them): the `web` group records only traced requests
        $this->app['router']->pushMiddlewareToGroup('web', 'bughub.trace:traced');
        Route::middleware('web')->group(function () {
            Route::get('admin/stats', fn () => response()->json(['orders' => 3]));
        });
    }

    private function as(string $type, int $id): static
    {
        return $this->actingAs(new GenericUser(['id' => $id, 'bh_type' => $type]));
    }

    private function trace(string $id = 'abc.1'): array
    {
        return ['X-BugHub-Trace' => $id];
    }

    public function test_alias_and_api_group_registration(): void
    {
        $router = $this->app['router'];
        $this->assertArrayHasKey('bughub.trace', $router->getMiddleware());
        $this->assertContains('bughub.trace', $router->getMiddlewareGroups()['api']);
        $this->app->boot();
        $this->assertContains('bughub.trace:traced', $router->getMiddlewareGroups()['web']);
    }

    public function test_code_is_kept_in_responses_and_other_requests_and_removed_in_what_is_sent_to_auth_paths(): void
    {
        $this->postJson('/api/coupons?code=WINTER25', ['code' => 'WINTER25'], $this->trace('c.1'))->assertStatus(422);
        $this->postJson('/api/auth/verify-otp?code=4821', ['phone' => '0555', 'code' => '4821', 'otp' => '4821'], $this->trace('c.2'))->assertStatus(422);

        $coupon = RequestLog::where('trace_id', 'c.1')->first();
        $this->assertStringContainsString('code=WINTER25', $coupon->path);
        $this->assertSame(['code' => 'WINTER25'], json_decode($coupon->request_body, true));
        $this->assertSame(['code' => ['The code field is invalid.']], json_decode($coupon->response_body, true)['errors']);
        $this->assertSame('COUPON_EXPIRED', json_decode($coupon->response_body, true)['code']);

        $otp = RequestLog::where('trace_id', 'c.2')->first();
        $this->assertStringNotContainsString('4821', $otp->path . $otp->request_body);
        $this->assertSame(['phone' => '0555', 'code' => '[removed]', 'otp' => '[removed]'], json_decode($otp->request_body, true));
        $this->assertSame('OTP_INVALID', json_decode($otp->response_body, true)['code']);
    }

    public function test_logs_and_other_text_stay_cautious_about_code(): void
    {
        $this->assertSame('sent code=[removed]', Sanitizer::clean('sent code=4821'));
        $this->assertSame(['code' => '[removed]'], Sanitizer::clean(['code' => '4821']));
        $this->assertSame(['code' => 'E42'], Sanitizer::clean(['code' => 'E42'], null, false));
        $this->assertSame(['otp' => '[removed]', 'token' => '[removed]'], Sanitizer::clean(['otp' => '1', 'token' => 't'], null, false));
    }

    public function test_on_web_routes_only_traced_requests_are_recorded(): void
    {
        $this->as('admin', 4)->getJson('/admin/stats')->assertOk();
        $this->assertSame(0, RequestLog::count());
        $this->as('admin', 4)->getJson('/admin/stats', $this->trace('web1.7-3'))->assertOk();
        $this->assertSame(['web1.7-3', '/admin/stats', 200], [RequestLog::first()->trace_id, RequestLog::first()->path, (int) RequestLog::first()->status]);
    }

    public function test_traced_request_is_recorded_with_sanitized_bodies_and_path(): void
    {
        $this->postJson('/api/echo?page=2&token=SECRET1', ['phone' => '1', 'password' => 'hunter2', 'note' => 'hi'], $this->trace('dev1.42'))->assertOk();

        $row = RequestLog::first();
        $this->assertSame('dev1.42', $row->trace_id);
        $this->assertSame('POST', $row->method);
        $this->assertStringStartsWith('/api/echo?page=2&token=[removed]', $row->path);
        $this->assertStringNotContainsString('SECRET1', $row->path);
        $this->assertSame(200, $row->status);
        $this->assertIsInt($row->duration_ms);
        $this->assertNull($row->account_type);
        $req = json_decode($row->request_body, true);
        $this->assertSame('[removed]', $req['password']);
        $this->assertSame('hi', $req['note']);
        $res = json_decode($row->response_body, true);
        $this->assertSame('[removed]', $res['token']);
        $this->assertSame('Sara', $res['name']);
    }

    public function test_trace_header_is_cleaned_and_goes_into_the_log_context(): void
    {
        $this->getJson('/api/plain', $this->trace('ab c/d<e>.f-g_' . str_repeat('z', 100)))->assertOk();
        $id = RequestLog::first()->trace_id;
        $this->assertSame(80, strlen($id));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $id);

        $this->getJson('/api/boom', $this->trace('ctx.9'));
        $log = file_get_contents(glob($this->dir . '/laravel*.log')[0]);
        $this->assertMatchesRegularExpression('/hello from the request.*"bughub_trace":"ctx\.9"/', $log);
    }

    public function test_recording_rules_trace_or_account(): void
    {
        $this->getJson('/api/plain')->assertOk();
        $this->assertSame(0, RequestLog::count(), 'no trace, no account');

        $this->as('user', 7)->getJson('/api/plain')->assertOk();
        $row = RequestLog::first();
        $this->assertSame(['user', '7', null], [$row->account_type, $row->account_id, $row->trace_id]);
        $this->assertNull($row->queries);
    }

    public function test_keeps_the_last_rows_per_account_and_prunes_by_age(): void
    {
        config(['bughub.request_log.keep' => 3]);
        for ($i = 0; $i < 5; $i++) {
            $this->as('user', 7)->getJson('/api/plain?n=' . $i);
        }
        $this->as('user', 8)->getJson('/api/plain?n=other');
        $this->assertSame(3, RequestLog::where('account_id', '7')->count());
        $this->assertSame(['/api/plain?n=2', '/api/plain?n=3', '/api/plain?n=4'], RequestLog::where('account_id', '7')->orderBy('id')->pluck('path')->all());
        $this->assertSame(1, RequestLog::where('account_id', '8')->count());

        RequestLog::where('account_id', '8')->update(['created_at' => now()->subDays(4)]);
        $this->artisan('bughub:prune-requests')->assertExitCode(0);
        $this->assertSame(0, RequestLog::where('account_id', '8')->count());
        $this->assertSame(3, RequestLog::count());
    }

    public function test_bodies_are_cut_and_binary_is_replaced(): void
    {
        $this->getJson('/api/big', $this->trace('big.1'));
        $this->getJson('/api/file', $this->trace('bin.1'));
        $this->post('/api/echo', ['a' => 'b', 'f' => UploadedFile::fake()->create('x.png', 10)], $this->trace('up.1'));

        $this->assertLessThanOrEqual(4096, strlen(RequestLog::where('trace_id', 'big.1')->value('response_body')));
        $this->assertTrue(mb_check_encoding(RequestLog::where('trace_id', 'big.1')->value('response_body'), 'UTF-8'));
        $this->assertSame('<binary 50 bytes>', RequestLog::where('trace_id', 'bin.1')->value('response_body'));
        $this->assertMatchesRegularExpression('/^<binary \d+ bytes>$/', RequestLog::where('trace_id', 'up.1')->value('request_body'));
    }

    public function test_queries_of_traced_requests_only_with_sanitized_bindings(): void
    {
        $this->as('user', 7)->getJson('/api/queries')->assertOk();
        $this->assertNull(RequestLog::first()->queries, 'no trace id: no SQL');

        $this->as('user', 7)->getJson('/api/queries', $this->trace('q.1'))->assertOk();
        $q = RequestLog::where('trace_id', 'q.1')->first()->queries;
        $this->assertCount(3, $q);
        $this->assertSame('select * from bughub_push_log where account_id = ? and error like ?', $q[0]['sql']);
        $this->assertSame('7', $q[0]['bindings'][0]);
        $this->assertSame(200, strlen($q[0]['bindings'][1]));
        $this->assertIsFloat($q[0]['time_ms'] + 0.0);
        $this->assertSame('testing', $q[0]['connection']);
        $this->assertStringContainsString('insert into', $q[1]['sql']);
        $this->assertSame(['user', '1', 'sent', 'password-reset'], array_slice($q[1]['bindings'], 0, 4));
    }

    public function test_secret_columns_in_bindings_are_removed(): void
    {
        $b = \AmirGaberDev\BugHub\Support\RequestRecorder::bindings('select * from users where email = ? and password = ? and api_token in (?, ?)', ['a@b.c', 'hunter2', 't1', 't2']);
        $this->assertSame(['a@b.c', '[removed]', '[removed]', '[removed]'], $b);
        $b = \AmirGaberDev\BugHub\Support\RequestRecorder::bindings('insert into users (name, password, remember_token) values (?, ?, ?)', ['n', 'p', 't']);
        $this->assertSame(['n', '[removed]', '[removed]'], $b);
        $b = \AmirGaberDev\BugHub\Support\RequestRecorder::bindings('update users set password = ?, name = ? where id = ?', ['p', 'n', 3]);
        $this->assertSame(['[removed]', 'n', 3], $b);
    }

    public function test_failed_query_and_full_exception_are_attached_to_the_traced_request(): void
    {
        $this->getJson('/api/broken', $this->trace('f.1'))->assertStatus(500);
        $row = RequestLog::where('trace_id', 'f.1')->first();
        $this->assertSame(500, $row->status);
        $failed = collect($row->queries)->firstWhere('error', '!=', null);
        $this->assertSame('select * from no_such_table where password = ?', $failed['sql']);
        $this->assertStringContainsString('no_such_table', $failed['error']);
        $this->assertStringNotContainsString('hunter2', json_encode($row->queries));
        $x = $row->exceptions[0];
        $this->assertSame(['class', 'message', 'file', 'line', 'trace'], array_keys($x));
        $this->assertStringContainsString('QueryException', $x['class']);
        $this->assertNotEmpty($x['trace']);
        $this->assertLessThanOrEqual(40, count($x['trace']));
        $this->assertMatchesRegularExpression('/^\S+:\d+ \S+/', $x['trace'][0]);
    }

    public function test_reported_exception_is_attached_to_an_account_request_too(): void
    {
        $this->as('user', 7)->getJson('/api/boom')->assertStatus(500);
        $row = RequestLog::first();
        $this->assertSame('DomainException', $row->exceptions[0]['class']);
        $this->assertSame('bad thing happened', $row->exceptions[0]['message']);
        $this->assertNull($row->queries);
    }

    public function test_the_agent_never_breaks_the_request(): void
    {
        config(['bughub.request_log.table' => 'missing_table']);
        $this->getJson('/api/plain', $this->trace('x.1'))->assertOk();
    }

    public function test_switches(): void
    {
        config(['bughub.request_log.enabled' => false]);
        $this->getJson('/api/plain', $this->trace('x.1'))->assertOk();
        $this->assertSame(0, RequestLog::count());
        config(['bughub.request_log.enabled' => true, 'bughub.enabled' => false]);
        $this->getJson('/api/plain', $this->trace('x.2'))->assertOk();
        $this->assertSame(0, RequestLog::count());
    }

    public function test_push_ids(): void
    {
        $id = BugHub::newPushId();
        $this->assertMatchesRegularExpression('/^[0-9a-z]{26}$/', $id);
        $this->assertNotSame($id, BugHub::newPushId());

        $this->assertSame($id, BugHub::logPush(new Account('user', 1), 'x', 'ios', 'sent', 200, null, $id));
        $generated = BugHub::logPush(new Account('user', 1), 'y', 'ios', 'sent');
        $this->assertNotNull($generated);
        $this->assertSame($id, PushLog::where('type', 'x')->value('push_id'));
        $this->assertSame($generated, PushLog::where('type', 'y')->value('push_id'));
        $this->assertNull(BugHub::logPush(null, 'x', null, 'sent'));

        $recent = BugHub::recentPushes(new Account('user', 1));
        $this->assertSame([$generated, $id], array_column($recent, 'push_id'));
    }

    public function test_recent_pushes_also_returns_the_pushes_a_report_names(): void
    {
        $old = BugHub::logPush(new Account('user', 1), 'old', null, 'sent');
        for ($i = 0; $i < 3; $i++) {
            BugHub::logPush(new Account('user', 1), 'n' . $i, null, 'sent');
        }
        $this->assertCount(2, BugHub::recentPushes(new Account('user', 1), 2));
        $this->assertContains($old, array_column(BugHub::recentPushes(new Account('user', 1), 2, [$old]), 'push_id'));
    }

    public function test_the_accounts_requests_are_those_of_the_reports_app_run_and_not_after_it(): void
    {
        $this->as('user', 7)->getJson('/api/plain?k=listed', $this->trace('ab12.r1-9'));
        $this->as('user', 7)->getJson('/api/plain?k=same-run', $this->trace('ab12.r1-2'));   // the app's own, older than its buffer
        $this->as('user', 7)->getJson('/api/plain?k=other-run', $this->trace('ab12.r0-4'));  // an earlier run of the app
        $this->as('user', 7)->getJson('/api/plain?k=other-device', $this->trace('ff99.x1-1'));
        $this->as('user', 7)->getJson('/api/plain?k=no-trace');                              // a client without the SDK
        $this->as('user', 7)->getJson('/api/plain?k=after', $this->trace('ab12.r1-11'));     // the app polling after the report
        RequestLog::where('path', 'like', '%k=after')->update(['created_at' => now()->addMinute()]);

        $rows = $this->hub('/bughub/enrich', ['phone' => '0501111111', 'app' => 'user', 'happened_ago' => 0, 'trace_ids' => ['ab12.r1-9'],
            'created_at' => now()->addSeconds(2)->toIso8601String()])->assertOk()->json('data.server_requests');
        $this->assertSame(['/api/plain?k=listed', '/api/plain?k=same-run', '/api/plain?k=no-trace'], array_column($rows, 'path'));
    }

    public function test_enrich_returns_server_requests_by_trace_then_by_account_and_time(): void
    {
        $this->as('user', 7)->getJson('/api/plain?by=account');
        $this->getJson('/api/plain?by=trace', $this->trace('t.1'));
        $this->as('user', 7)->getJson('/api/plain?by=both', $this->trace('t.2'));
        $this->as('captain', 9)->getJson('/api/plain?other=1');
        $this->getJson('/api/plain?by=other-trace', $this->trace('t.3'));
        RequestLog::where('path', '/api/plain?by=account')->update(['created_at' => now()->subMinutes(3)]);
        $this->as('user', 7)->getJson('/api/plain?by=old');
        RequestLog::where('path', '/api/plain?by=old')->update(['created_at' => now()->subHours(3)]);

        $r = $this->hub('/bughub/enrich', ['phone' => '0501111111', 'app' => 'user', 'happened_ago' => 0, 'trace_ids' => ['t.1', 't.2'], 'push_ids' => ['p1']]);
        $r->assertOk();
        $rows = $r->json('data.server_requests');
        $this->assertSame(['/api/plain?by=account', '/api/plain?by=trace', '/api/plain?by=both'], array_column($rows, 'path'), 'by trace and by account, oldest first; the old and other-account rows are out');
        $this->assertSame(['trace_id', 'at', 'method', 'path', 'status', 'duration_ms', 'response_body'], array_keys($rows[1]));
        $this->assertSame('t.1', $rows[1]['trace_id']);
        $this->assertSame('GET', $rows[1]['method']);
        $this->assertSame(200, $rows[1]['status']);
        $this->assertSame('plain', $rows[1]['response_body']);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(DATE_ATOM, $rows[1]['at']));
        $this->assertSame('/api/plain?by=account', $rows[0]['path']);
        $this->as('user', 7)->postJson('/api/echo', ['password' => 'p', 'note' => 'n'], $this->trace('t.9'));
        $last = collect($this->hub('/bughub/enrich', ['phone' => '0501111111', 'trace_ids' => ['t.9']])->json('data.server_requests'))->last();
        $this->assertSame(['password' => '[removed]', 'note' => 'n'], json_decode($last['request_body'], true));
        $this->assertSame('[removed]', json_decode($last['response_body'], true)['token']);
        $this->assertArrayNotHasKey('trace_id', $rows[0]);
        // existing keys are still there
        foreach (['happened_ago', 'account_found', 'reporter_state', 'snapshots', 'agent'] as $k) {
            $this->assertArrayHasKey($k, $r->json('data'));
        }
    }

    public function test_enrich_caps_server_requests_at_fifty_newest_last(): void
    {
        config(['bughub.request_log.keep' => 500]);
        for ($i = 0; $i < 55; $i++) {
            RequestLog::create(['trace_id' => 'c.' . $i, 'method' => 'GET', 'path' => '/p' . $i, 'status' => 200, 'created_at' => now()]);
        }
        $ids = array_map(fn ($i) => 'c.' . $i, range(0, 59));   // more trace ids than the 50 the hub may send: the extra are ignored
        $rows = $this->hub('/bughub/enrich', ['phone' => '0501111111', 'trace_ids' => $ids])->json('data.server_requests');
        $this->assertCount(50, $rows);
        $this->assertSame('/p49', $rows[49]['path']);
    }

    public function test_enrich_log_entries_are_whole_with_trace_id_and_forty_frames(): void
    {
        $frames = '';
        for ($i = 0; $i < 60; $i++) {
            $frames .= "#{$i} /app/Foo{$i}.php({$i}): Foo->bar()\n";
        }
        $file = $this->dir . '/laravel-' . date('Y-m-d') . '.log';
        $t = now()->subMinutes(2)->format('Y-m-d H:i:s');
        file_put_contents($file, "[$t] testing.ERROR: Trip failed for user_id: 7 {\"bughub_trace\":\"log.1\",\"trip\":5} []\n"
            . "[$t] testing.ERROR: Boom {\"bughub_trace\":\"log.2\",\"exception\":\"[object] (RuntimeException(code: 0): Boom at /app/X.php:10)\n[stacktrace]\n{$frames}#60 {main}\n\"} \n"
            . "[$t] testing.INFO: unrelated\n");

        $r = $this->hub('/bughub/enrich', ['phone' => '0501111111', 'trace_ids' => ['log.2']]);
        $d = $r->json('data');
        $entries = $d['server_log_entries'];
        $this->assertCount(2, $entries);
        $this->assertSame('log.1', $entries[0]['trace_id']);
        $this->assertSame('error', $entries[0]['level']);
        $this->assertSame('Trip failed for user_id: 7', $entries[0]['message']);
        $this->assertSame(5, $entries[0]['context']['trip']);
        $this->assertSame('log.2', $entries[1]['trace_id']);
        $this->assertStringContainsString('RuntimeException', $entries[1]['message']);
        $this->assertCount(40, $entries[1]['stack_trace']);
        $this->assertSame('#0 /app/Foo0.php(0): Foo->bar()', $entries[1]['stack_trace'][0]);
        // the old key stays, as text, with the same cut
        $this->assertStringContainsString('user_id: 7', $d['server_logs']);
        $this->assertStringContainsString('#39 /app/Foo39.php', $d['server_logs']);
        $this->assertStringNotContainsString('#40 /app/Foo40.php', $d['server_logs']);
        $this->assertStringContainsString('more frames', $d['server_logs']);
        $this->assertStringNotContainsString('unrelated', $d['server_logs']);
    }
}

class NoAutoTraceTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('bughub.trace.auto', false);
    }

    public function test_auto_push_can_be_turned_off_but_the_alias_stays(): void
    {
        $router = $this->app['router'];
        $this->assertArrayHasKey('bughub.trace', $router->getMiddleware());
        $this->assertNotContains('bughub.trace', $router->getMiddlewareGroups()['api'] ?? []);
    }
}
