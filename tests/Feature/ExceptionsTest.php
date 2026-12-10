<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Models\RequestLog;
use AmirGaberDev\BugHub\Support\ExceptionGate;
use AmirGaberDev\BugHub\Support\ExceptionReporter;
use AmirGaberDev\BugHub\Support\HubClient;
use AmirGaberDev\BugHub\Support\Signature;
use AmirGaberDev\BugHub\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

/** Automatic errors: the app's own exceptions reach the hub, and the error page has the report button. */
class ExceptionsTest extends TestCase
{
    /** @var array<int, array> what reached the hub */
    private array $got = [];

    private mixed $answer = null;

    private string $views;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $this->views = sys_get_temp_dir() . '/bughub-test-views-' . getmypid();
        @mkdir($this->views, 0775, true);
        $app['config']->set('view.paths', [$this->views]);
        $app['config']->set('bughub.exceptions.in_tests', true);
        $app['config']->set('bughub.exceptions.state_file', sys_get_temp_dir() . '/bughub-test-state/exceptions-' . getmypid() . '.json');
        $app['config']->set('bughub.widget.commit', 'abc1234');
        $app['config']->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('bughub.widget.guard', 'admin');
        $app['config']->set('app.debug', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(config('bughub.exceptions.state_file'));
        $this->got = [];
        Http::fake(function ($request) {
            if ($this->answer === 'down') {
                throw new \Illuminate\Http\Client\ConnectionException('no route to the hub');
            }
            $this->got = array_merge($this->got, json_decode($request->body(), true)['exceptions'] ?? []);

            return Http::response(is_array($this->answer) ? $this->answer : ['data' => ['enabled' => true]], 202);
        });
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $this->app['router']->pushMiddlewareToGroup('api', 'bughub.trace');
        $this->app['router']->pushMiddlewareToGroup('web', 'bughub.trace:traced');
        file_put_contents($this->views . '/trips.blade.php', "<html><body>\n<h1>Trips</h1>\n{{ throw new \\DomainException('a trip without a driver') }}\n</body></html>");
        Route::middleware('web')->group(function () {
            Route::get('admin/trips/{id}', fn () => view('trips'))->name('admin.trips');
            Route::get('admin/fine', fn () => '<html><body>fine</body></html>');
            Route::get('admin/quiet', function () {
                report(new \DomainException('reported, the page is fine'));

                return '<html><body>fine</body></html>';
            });
            Route::get('admin/down', fn () => response('<html><body>down</body></html>', 503));
            Route::get('admin/json', fn () => response()->json(['message' => 'x'], 500));
        });
        Route::middleware('api')->prefix('api')->group(function () {
            Route::post('boom', fn () => throw new \DomainException('bad thing token=abc123'))->name('api.boom');
            Route::get('query', fn () => DB::select('select * from no_such_table where password = ? and id = ?', ['hunter2', 5]));
            Route::get('missing', fn () => abort(404));
            Route::get('invalid', fn () => throw ValidationException::withMessages(['a' => 'b']));
            Route::get('loop', function () {
                for ($i = 0; $i < 9; $i++) {
                    report(new \DomainException('same place'));
                }
            });
        });
    }

    private function admin(): static
    {
        return $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Sara', 'phone' => '0555123456']), 'admin');
    }

    public function test_an_api_exception_goes_out_after_the_response_with_all_of_it(): void
    {
        $this->actingAs(new GenericUser(['id' => 3, 'bh_type' => 'captain']));
        $this->postJson('/api/boom?token=zzz', ['password' => 'x', 'name' => 'Ali'], ['X-BugHub-Trace' => 'ab.cd-1'])->assertStatus(500);

        $this->assertCount(1, $this->got);
        $x = $this->got[0];
        $this->assertSame('DomainException', $x['class']);
        $this->assertSame('bad thing token=[removed]', $x['message']);
        $this->assertStringEndsWith('ExceptionsTest.php', $x['file']);
        $this->assertNotEmpty($x['trace']);
        $this->assertLessThanOrEqual(40, count($x['trace']));
        $this->assertSame('request', $x['kind']);
        $this->assertSame(['POST', 'api.boom', 'api/boom', '500'], [$x['request']['method'], $x['request']['route'], $x['request']['uri'], (string) $x['request']['status']]);
        $this->assertStringNotContainsString('zzz', $x['request']['path']);
        $this->assertSame('{"password":"[removed]","name":"Ali"}', $x['request']['body']);
        $this->assertSame(['type' => 'captain', 'id' => '3'], $x['account']);
        $this->assertSame('ab.cd-1', $x['trace_id']);
        $this->assertSame('abc1234', $x['commit']);
        $this->assertSame('backend', $x['part']);
        $this->assertSame(1, $x['count']);
        Http::assertSent(function ($r) {
            $ts = $r->header('X-BugHub-Timestamp')[0];

            return $r->url() === 'https://hub.test/api/server/v1/exceptions' && hash_equals(Signature::forRequest($ts, 'POST', '/api/server/v1/exceptions', $r->body(), self::KEY), $r->header('X-BugHub-Signature')[0]);
        });
    }

    public function test_what_is_not_an_error_stays_home(): void
    {
        $this->getJson('/api/missing')->assertStatus(404);
        $this->getJson('/api/invalid')->assertStatus(422);
        $this->get('/nowhere')->assertStatus(404);
        $this->getJson('/admin/fine')->assertOk();
        Log::error('a line without an exception');
        config(['bughub.exceptions.ignore' => [\LogicException::class]]);
        report(new \DomainException('ignored by its parent'));
        report(new \Symfony\Component\Console\Exception\CommandNotFoundException('a typo in the terminal'));
        $this->assertSame([], $this->got);
    }

    public function test_a_failed_query_sends_its_sql_without_secrets(): void
    {
        $this->getJson('/api/query')->assertStatus(500);
        $x = $this->got[0];
        $this->assertStringContainsString('no_such_table', $x['sql']['sql']);
        $this->assertSame(['[removed]', 5], $x['sql']['bindings']);
        $this->assertStringContainsString('no such table', $x['sql']['error']);
        $this->assertStringNotContainsString('hunter2', json_encode($x));
        $this->assertNotEmpty($x['previous']);
    }

    public function test_a_view_is_named_by_its_blade_file_and_the_exception_inside_it(): void
    {
        $this->admin()->get('/admin/trips/9')->assertStatus(500);
        $x = $this->got[0];
        $this->assertSame('DomainException', $x['class']);
        $this->assertStringEndsWith('trips.blade.php', $x['app_file'] ?? $x['file']);
        $this->assertSame('admin/trips/{id}', $x['request']['uri']);
        $this->assertSame(['type' => 'admin', 'id' => '7'], $x['account']);
    }

    public function test_jobs_commands_and_reported_ones(): void
    {
        dispatch(new \AmirGaberDev\BugHub\Tests\Fixtures\BrokenJob());
        $io = [new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\NullOutput()];
        event(new \Illuminate\Console\Events\CommandStarting('trips:close', ...$io));
        event(new \Illuminate\Console\Events\CommandStarting('cache:clear', ...$io));
        event(new \Illuminate\Console\Events\CommandFinished('cache:clear', ...[...$io, 0]));
        report(new \RuntimeException('in a command'));
        Log::error('it failed', ['exception' => new \ErrorException('logged only')]);
        $this->assertSame(['in a job', 'in a command', 'logged only'], array_column($this->got, 'message'));
        $this->assertSame('job', $this->got[0]['kind']);
        $this->assertNotEmpty($this->got[0]['job']);
        $this->assertSame(['command', 'trips:close'], [$this->got[1]['kind'], $this->got[1]['command']]);
        $this->assertArrayNotHasKey('request', $this->got[1]);
    }

    public function test_a_flood_is_capped_and_counted(): void
    {
        $this->getJson('/api/loop')->assertOk();
        $this->assertCount(5, $this->got);                       // at most five in a request
        $this->getJson('/api/loop');
        $this->assertCount(5, $this->got);                       // and five of one error in a minute
        $state = json_decode(file_get_contents(config('bughub.exceptions.state_file')), true);
        foreach ($state['keys'] as &$k) {
            $k['at'] -= 61;
        }
        $state['all']['at'] -= 61;
        file_put_contents(config('bughub.exceptions.state_file'), json_encode($state));
        $this->getJson('/api/loop');
        $this->assertSame(6, $this->got[5]['count']);            // what was held back is in the next one's count

        config(['bughub.exceptions.per_minute' => 1]);
        @unlink(config('bughub.exceptions.state_file'));
        $this->assertSame(1, ExceptionGate::pass('a'));
        $this->assertSame(0, ExceptionGate::pass('b'));
    }

    public function test_a_hub_that_is_down_breaks_nothing_and_is_left_alone(): void
    {
        $this->answer = 'down';
        $this->postJson('/api/boom')->assertStatus(500)->assertJsonPath('message', 'bad thing token=abc123');
        $this->answer = null;
        $this->postJson('/api/boom')->assertStatus(500);
        $this->assertSame([], $this->got);                       // not tried again for a minute

        @unlink(config('bughub.exceptions.state_file'));
        $this->answer = ['data' => ['enabled' => false]];        // switched off in the hub
        $this->postJson('/api/boom');
        $this->got = [];
        $this->postJson('/api/boom');
        $this->assertSame([], $this->got);
    }

    public function test_the_agents_own_failures_are_never_reported(): void
    {
        $this->answer = 'down';
        try {
            (new HubClient())->get('reports');
        } catch (\Throwable $e) {
            $this->answer = null;
            report($e);
        }
        $this->assertSame([], $this->got);
        // it runs under the agent's middleware: that is the app's own
        $this->getJson('/api/boom', ['X-BugHub-Trace' => 'a']);
        $this->postJson('/api/boom');
        $this->assertCount(1, $this->got);
    }

    public function test_the_switch_and_the_apps_own_tests(): void
    {
        config(['bughub.exceptions.in_tests' => false]);
        $this->postJson('/api/boom')->assertStatus(500);
        config(['bughub.exceptions.in_tests' => true, 'bughub.exceptions.enabled' => false]);
        $this->postJson('/api/boom')->assertStatus(500);
        config(['bughub.exceptions.enabled' => true, 'bughub.server_key' => '']);
        $this->postJson('/api/boom')->assertStatus(500);
        $this->assertSame([], $this->got);
    }

    /* ------------------------------------------------------------------ the request log and the error page */

    public function test_a_page_that_fails_is_in_the_request_log_and_others_are_not(): void
    {
        $this->admin()->get('/admin/fine')->assertOk();
        $this->assertSame(0, RequestLog::count());
        $this->admin()->get('/admin/trips/9')->assertStatus(500);
        $row = RequestLog::sole();
        $this->assertMatchesRegularExpression('/^page\.[0-9a-f]{16}$/', $row->trace_id);
        $this->assertSame(['admin', '7', '/admin/trips/9', 500], [$row->account_type, $row->account_id, $row->path, (int) $row->status]);
        $this->assertStringContainsString('a trip without a driver', $row->exceptions[0]['message']);
        $this->assertNull($row->response_body);
        $this->assertSame($row->trace_id, $this->got[0]['trace_id']);

        $this->admin()->get('/admin/quiet')->assertOk();         // fine to look at, but something was reported
        $this->assertSame(2, RequestLog::count());
        $this->assertSame(200, (int) RequestLog::latest('id')->first()->status);
    }

    public function test_an_error_page_has_the_report_button_that_names_its_exception(): void
    {
        foreach ([true, false] as $debug) {
            config(['app.debug' => $debug]);
            $html = $this->admin()->get('/admin/trips/9')->assertStatus(500)->getContent();
            $this->assertSame(1, substr_count($html, '<div class="bughub-error-page"'), $debug ? 'debug' : 'production');
            $this->assertStringContainsString(__('bughub::messages.widget_error_button'), $html);
            preg_match('/window\.BugHubConfig = (\{.*?\});<\/script>/', $html, $m);
            $config = json_decode($m[1], true);
            $this->assertSame(['GET', '/admin/trips/9', 500], [$config['page']['method'], $config['page']['url'], $config['page']['status']]);
            $this->assertSame(RequestLog::latest('id')->first()->trace_id, $config['page']['trace_id']);
            $this->assertLessThan(strripos($html, '</body>'), strpos($html, 'bughub-error-page'));
            if (! $debug) {
                $this->assertStringNotContainsString('a trip without a driver', $html);   // the production page still tells nothing
            }
        }
        $html = $this->admin()->get('/admin/down')->assertStatus(503)->getContent();
        $this->assertStringContainsString('bughub-error-page', $html);
        $this->assertStringContainsString('>down<', $html);
    }

    public function test_guests_apis_and_a_hidden_widget_get_their_page_as_it_was(): void
    {
        $this->assertStringNotContainsString('bughub', $this->get('/admin/down')->assertStatus(503)->getContent());
        $this->admin();
        $this->assertStringNotContainsString('bughub-error-page', $this->postJson('/api/boom')->getContent());
        $this->assertStringNotContainsString('bughub-error-page', $this->get('/admin/json')->getContent());
        $this->assertStringNotContainsString('bughub-error-page', $this->getJson('/admin/down')->getContent());
        $this->assertStringNotContainsString('bughub-error-page', $this->get('/admin/fine')->getContent());
        BugHub::showWidgetUsing(fn () => false);
        $this->assertStringNotContainsString('bughub-error-page', $this->get('/admin/down')->getContent());
        BugHub::reset();
        config(['bughub.widget.enabled' => false]);
        $this->assertStringNotContainsString('bughub-error-page', $this->get('/admin/down')->getContent());
    }

    public function test_the_error_pages_button_respects_a_csp_nonce(): void
    {
        if (! class_exists(\Illuminate\Foundation\Vite::class)) {
            $this->markTestSkipped('no Vite nonce here');
        }
        app(\Illuminate\Foundation\Vite::class)->useCspNonce('n0nce');
        $html = $this->admin()->get('/admin/down')->getContent();
        $this->assertSame(substr_count($html, '<style') + substr_count($html, '<script'), substr_count($html, 'nonce="n0nce"'));
        $this->assertStringNotContainsString(' style="', $html);
    }

    public function test_the_handler_still_logs(): void
    {
        $logged = 0;
        $this->app['events']->listen(\Illuminate\Log\Events\MessageLogged::class, function () use (&$logged) { $logged++; });
        $this->app->make(ExceptionHandler::class)->report(new \DomainException('x'));
        $this->assertSame(1, $logged);
        $this->assertCount(1, $this->got);                       // the handler and its log line are one exception
        $this->assertSame([], ExceptionReporter::pending());
    }
}
