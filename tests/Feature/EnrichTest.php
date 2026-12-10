<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Support\Account;
use AmirGaberDev\BugHub\Support\Signature;
use AmirGaberDev\BugHub\Tests\TestCase;

class EnrichTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/bughub-test-logs';
        @mkdir($this->dir, 0775, true);
        array_map('unlink', glob($this->dir . '/*'));
    }

    private function log(string $minutesAgo, string $text): void
    {
        file_put_contents($this->dir . '/laravel-' . date('Y-m-d') . '.log', '[' . now()->subMinutes((int) $minutesAgo)->format('Y-m-d H:i:s') . '] testing.ERROR: ' . $text . "\n", FILE_APPEND);
    }

    public function test_rejects_bad_signature_and_old_timestamp(): void
    {
        $this->hub('/bughub/enrich', ['phone' => '0501111111'], null, 'wrong-key')->assertStatus(401);
        $this->hub('/bughub/enrich', ['phone' => '0501111111'], time() - 1000)->assertStatus(401);
        $this->postJson('/bughub/enrich', ['phone' => '0501111111'])->assertStatus(401);
    }

    public function test_answer_is_signed_and_has_all_sections(): void
    {
        $this->log('2', 'push failed for user_id: 7');
        $this->log('2', 'trip_id: 4242 cancelled by system');
        $this->log('2', 'unrelated line for 999');
        BugHub::logPush(new Account('user', 7), 'trip_started', 'android', 'sent', 200);
        BugHub::logPush(new Account('captain', 9), 'trip_request', 'ios', 'failed', 404, 'UNREGISTERED');

        $r = $this->hub('/bughub/enrich', ['report_id' => 1, 'phone' => '0501111111', 'other_phone' => '0502222222', 'app' => 'user', 'happened_ago' => 5]);
        $r->assertOk();
        $body = $r->getContent();
        $ts = $r->headers->get('X-BugHub-Timestamp');
        $this->assertTrue(Signature::valid((string) $ts, (string) $r->headers->get('X-BugHub-Signature'), $body, self::KEY, 300));

        $d = $r->json('data');
        $this->assertTrue($r->json('ok'));
        $this->assertTrue($d['account_found']);
        $this->assertSame(5, $d['happened_ago']);
        $this->assertStringContainsString('user_id: 7', $d['server_logs']);
        $this->assertStringContainsString('trip_id: 4242', $d['server_logs']);
        $this->assertStringNotContainsString('unrelated', $d['server_logs']);
        $this->assertSame('trip_started', $d['pushes'][0]['type']);
        $this->assertSame('failed', $d['other_party']['pushes'][0]['result']);
        $this->assertSame('captain', $d['other_party']['account']['type']);
        $this->assertSame(4242, $d['snapshots']['trip']['id']);
        $this->assertSame('[removed]', $d['snapshots']['trip']['password']);
        $this->assertStringNotContainsString('0501111111', $body);
    }

    public function test_pushes_are_those_of_the_reports_app_run(): void
    {
        $user = new Account('user', 7);
        $at = fn (string $name, int $minutesAgo) => \AmirGaberDev\BugHub\Models\PushLog::where('push_id', BugHub::logPush($user, $name, 'android', 'sent'))
            ->update(['created_at' => now()->subMinutes($minutesAgo)]);
        $at('yesterday', 60 * 24);       // an old push: not this run's
        $at('before_launch', 25);        // more than 10 minutes before the launch
        $at('just_before', 15);          // within 10 minutes before the launch (the app may have been killed and reopened by it)
        foreach (range(1, 25) as $i) {
            $at("during_$i", 10);
        }
        $at('after_report', 0);          // the team's reply to the report: after it was sent
        $named = BugHub::logPush($user, 'named_old', 'android', 'sent');
        \AmirGaberDev\BugHub\Models\PushLog::where('push_id', $named)->update(['created_at' => now()->subDays(2)]);

        $payload = ['report_id' => 1, 'phone' => '0501111111', 'app' => 'user', 'push_ids' => [$named],
            'app_started_at' => now()->subMinutes(14)->toIso8601String(), 'created_at' => now()->subMinutes(2)->toIso8601String()];
        $types = array_column($this->hub('/bughub/enrich', $payload)->assertOk()->json('data.pushes'), 'type');

        // at most 20 from the window, plus the push the report names
        $this->assertCount(21, $types);
        $this->assertContains('named_old', $types);
        $this->assertNotContains('yesterday', $types);
        $this->assertNotContains('before_launch', $types);
        $this->assertNotContains('after_report', $types);

        // a small window: the one before the launch is there; without a run start, the hour before the report
        $payload['created_at'] = now()->subMinutes(13)->toIso8601String();
        $types = array_column($this->hub('/bughub/enrich', $payload)->assertOk()->json('data.pushes'), 'type');
        $this->assertContains('just_before', $types);
        $this->assertNotContains('before_launch', $types);
        unset($payload['app_started_at']);
        $types = array_column($this->hub('/bughub/enrich', $payload)->assertOk()->json('data.pushes'), 'type');
        $this->assertContains('before_launch', $types);
        $this->assertNotContains('yesterday', $types);
    }

    public function test_unknown_phone_still_answers(): void
    {
        $r = $this->hub('/bughub/enrich', ['phone' => '0599999999']);
        $r->assertOk();
        $this->assertFalse($r->json('data.account_found'));
    }

    public function test_a_failing_provider_does_not_break_the_answer(): void
    {
        config(['bughub.context_providers' => [FailingProvider::class]]);
        $r = $this->hub('/bughub/enrich', ['phone' => '0501111111']);
        $r->assertOk();
        $this->assertArrayHasKey('boom', $r->json('data.provider_errors'));
    }

    public function test_disabled_agent_refuses(): void
    {
        config(['bughub.enabled' => false]);
        $this->hub('/bughub/enrich', ['phone' => '0501111111'])->assertStatus(401);
    }
}

class FailingProvider implements \AmirGaberDev\BugHub\Contracts\ContextProvider
{
    public function name(): string
    {
        return 'boom';
    }

    public function provide(\AmirGaberDev\BugHub\Support\EnrichContext $context): ?array
    {
        throw new \RuntimeException('no');
    }
}
