<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\Support\Signature;
use AmirGaberDev\BugHub\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class DeployedCommandTest extends TestCase
{
    private string $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = sys_get_temp_dir() . '/bughub-test-repo-' . uniqid();
        mkdir($this->repo);
        $this->git('init -q');
        foreach (['a', 'b', 'c'] as $n) {
            file_put_contents("{$this->repo}/$n", $n);
            $this->git("add . && git -c user.name=t -c user.email=t@t commit -qm $n");
        }
        config(['bughub.deploy.git_path' => $this->repo]);
        @unlink(config('bughub.deploy.state_file'));
    }

    private function git(string $c): string
    {
        return trim((string) shell_exec("cd {$this->repo} && git $c 2>&1"));
    }

    public function test_sends_commits_since_last_deploy_signed_and_stores_head(): void
    {
        Http::fake(['hub.test/*' => Http::response(['data' => ['released' => [5]]])]);
        $first = $this->git('rev-list --max-parents=0 HEAD');
        @mkdir(dirname(config('bughub.deploy.state_file')), 0775, true);
        file_put_contents(config('bughub.deploy.state_file'), $first);
        $head = $this->git('rev-parse HEAD');

        $this->artisan('bughub:deployed')->expectsOutputToContain('released reports: 5')->assertExitCode(0);

        Http::assertSent(function (Request $r) use ($head, $first) {
            $body = $r->body();
            $uri = '/api/server/v1/deployments';
            $ok = $r->url() === 'https://hub.test' . $uri
                && $r->header('X-BugHub-Project')[0] === 'demo'
                && $r->header('X-BugHub-Signature')[0] === Signature::forRequest($r->header('X-BugHub-Timestamp')[0], 'POST', $uri, $body, self::KEY);
            $data = json_decode($body, true);

            return $ok && $data['part'] === 'backend' && count($data['commits']) === 2 && $data['commits'][0] === $head && ! in_array($first, $data['commits']);
        });
        $this->assertSame($head, trim(file_get_contents(config('bughub.deploy.state_file'))));
    }

    public function test_sends_the_resolvers_account_map_when_it_tells_it(): void
    {
        Http::fake(['hub.test/*' => Http::response(['data' => ['released' => []]])]);
        config(['bughub.account_resolver' => \AmirGaberDev\BugHub\Tests\Fakes\MappedResolver::class]);
        $this->artisan('bughub:deployed')->assertExitCode(0);
        Http::assertSent(function (Request $r) {
            $map = json_decode($r->body(), true)['resolver'] ?? null;

            return $map === [
                ['word' => 'company', 'model' => \AmirGaberDev\BugHub\Tests\Fakes\FakeResolver::class, 'exists' => true],
                ['word' => 'driver', 'model' => 'App\\Models\\Nowhere', 'exists' => false],
            ];
        });
    }

    public function test_a_resolver_without_a_map_sends_none(): void
    {
        Http::fake(['hub.test/*' => Http::response(['data' => ['released' => []]])]);
        config(['bughub.account_resolver' => \AmirGaberDev\BugHub\Tests\Fakes\FakeResolver::class]);
        $this->artisan('bughub:deployed')->assertExitCode(0);
        Http::assertSent(fn (Request $r) => ! array_key_exists('resolver', json_decode($r->body(), true)));
    }

    public function test_hub_failure_never_fails_the_deploy_and_keeps_state(): void
    {
        Http::fake(['hub.test/*' => Http::response(['message' => 'down'], 500)]);
        $this->artisan('bughub:deployed')->assertExitCode(0);
        $this->assertFileDoesNotExist(config('bughub.deploy.state_file'));
    }

    public function test_not_configured_sends_nothing(): void
    {
        Http::fake();
        config(['bughub.server_key' => '']);
        $this->artisan('bughub:deployed')->assertExitCode(0);
        Http::assertNothingSent();
    }
}
