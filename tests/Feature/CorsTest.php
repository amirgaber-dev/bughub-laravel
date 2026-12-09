<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\Tests\TestCase;
use Illuminate\Support\Facades\Route;

/** A front end on another origin (Nuxt, Next.js…) sends X-BugHub-Trace: the preflight must allow it. */
class CorsTest extends TestCase
{
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('cors', [
            'paths' => ['api/*'], 'allowed_methods' => ['*'], 'allowed_origins' => ['http://localhost:3000'],
            'allowed_origins_patterns' => [], 'allowed_headers' => ['Content-Type', 'Authorization'],
            'exposed_headers' => [], 'max_age' => 0, 'supports_credentials' => false,
        ]);
    }

    protected function defineRoutes($router)
    {
        Route::middleware('api')->prefix('api')->post('orders', fn () => response()->json(['ok' => true]));
    }

    private function preflight()
    {
        // the Laravel 9 test kernel has no HandleCors; an app's kernel has it (Laravel 9.2+)
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        if (! $kernel->hasMiddleware(\Illuminate\Http\Middleware\HandleCors::class)) {
            $kernel->prependMiddleware(\Illuminate\Http\Middleware\HandleCors::class);
        }

        return $this->call('OPTIONS', '/api/orders', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-bughub-trace',
        ]);
    }

    public function test_a_listed_cors_config_gets_the_trace_header(): void
    {
        $this->assertContains('X-BugHub-Trace', config('cors.allowed_headers'));
        $this->assertContains('Authorization', config('cors.allowed_headers'));
        $res = $this->preflight();
        $res->assertSuccessful();   // 204 (Laravel 10+) or 200 (Laravel 9)
        $this->assertStringContainsStringIgnoringCase('x-bughub-trace', (string) $res->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame('http://localhost:3000', $res->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_it_is_added_once_and_a_wildcard_is_left_alone(): void
    {
        $provider = new \AmirGaberDev\BugHub\BugHubServiceProvider($this->app);
        (fn () => $this->allowTraceHeaderInCors())->call($provider);
        $this->assertSame(1, collect(config('cors.allowed_headers'))->filter(fn ($h) => strcasecmp($h, 'X-BugHub-Trace') === 0)->count());

        config(['cors.allowed_headers' => ['*']]);
        (fn () => $this->allowTraceHeaderInCors())->call($provider);
        $this->assertSame(['*'], config('cors.allowed_headers'));
    }
}
