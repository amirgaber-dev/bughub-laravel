<?php

namespace AmirGaberDev\BugHub\Tests;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\BugHubServiceProvider;
use AmirGaberDev\BugHub\Support\Signature;
use AmirGaberDev\BugHub\Tests\Fakes\{FakeResolver, FakeSender, FakeSnapshot};
use Orchestra\Testbench\TestCase as Base;

abstract class TestCase extends Base
{
    protected const KEY = 'test-server-key';

    protected function getPackageProviders($app)
    {
        return [BugHubServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('bughub.hub_url', 'https://hub.test');
        $app['config']->set('bughub.project', 'demo');
        $app['config']->set('bughub.server_key', self::KEY);
        $app['config']->set('bughub.account_resolver', FakeResolver::class);
        $app['config']->set('bughub.push_sender', FakeSender::class);
        $app['config']->set('bughub.context_providers', [FakeSnapshot::class]);
        $app['config']->set('bughub.logs.glob', sys_get_temp_dir() . '/bughub-test-logs/laravel*.log');
        $app['config']->set('bughub.deploy.state_file', sys_get_temp_dir() . '/bughub-test-state/sha');
    }

    protected function setUp(): void
    {
        parent::setUp();
        BugHub::reset();
        FakeSender::$sent = [];
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->artisan('migrate', ['--database' => 'testing'])->run();
    }

    /** A signed hub → server call. */
    protected function hub(string $path, array $payload, ?int $ts = null, ?string $key = null)
    {
        $body = json_encode($payload);
        $ts = (string) ($ts ?? time());

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_BUGHUB_TIMESTAMP' => $ts,
            'HTTP_X_BUGHUB_SIGNATURE' => Signature::forBody($ts, $body, $key ?? self::KEY),
        ], $body);
    }
}
