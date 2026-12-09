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
