<?php

namespace AmirGaberDev\BugHub\Tests\Feature;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Models\PushLog;
use AmirGaberDev\BugHub\Support\Account;
use AmirGaberDev\BugHub\Tests\Fakes\FakeSender;
use AmirGaberDev\BugHub\Tests\TestCase;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notification;

class NotifyAndPushLogTest extends TestCase
{
    public function test_notify_reaches_the_push_sender(): void
    {
        $r = $this->hub('/bughub/notify', ['report_id' => 12, 'event' => 'reply', 'status' => 'open', 'part' => 'backend', 'phone' => '0501111111', 'summary' => 'We replied']);
        $r->assertOk()->assertJson(['ok' => true, 'sent' => true]);
        $this->assertSame('user:7', FakeSender::$sent[0][0]);
        $this->assertSame('bug_report_update', FakeSender::$sent[0][1]['type']);
        $this->assertSame(12, FakeSender::$sent[0][1]['bug_report_id']);
    }

    public function test_notify_reaches_the_account_of_the_app_that_reported(): void
    {
        // one number, a customer and a captain: the hub names the report's app
        $this->hub('/bughub/notify', ['report_id' => 5, 'event' => 'status', 'phone' => '0503333333', 'app' => 'captain'])->assertOk()->assertJson(['sent' => true]);
        $this->hub('/bughub/notify', ['report_id' => 6, 'event' => 'status', 'phone' => '0503333333', 'app' => 'user'])->assertOk()->assertJson(['sent' => true]);
        // an older hub sends no app: as before, the resolver's own choice
        $this->hub('/bughub/notify', ['report_id' => 7, 'event' => 'status', 'phone' => '0503333333'])->assertOk()->assertJson(['sent' => true]);
        $this->assertSame(['captain:12', 'user:11', 'user:11'], array_column(FakeSender::$sent, 0));
    }

    public function test_notify_reaches_the_testers_devices_with_nobody_signed_in(): void
    {
        $sender = new class implements \AmirGaberDev\BugHub\Contracts\DevicePushSender {
            public static array $devices = [];

            public function send(Account $account, array $data): bool
            {
                throw new \LogicException('the devices have it already');
            }

            public function sendToDevices(array $tokens, array $data): bool
            {
                self::$devices[] = [$tokens, $data['bug_report_id']];

                return true;
            }
        };
        config(['bughub.push_sender' => $sender::class]);
        $this->hub('/bughub/notify', ['report_id' => 9, 'event' => 'reply', 'phone' => '0501111111', 'push_tokens' => ['fcm-1', 'fcm-1', '', 'fcm-2']])->assertOk()->assertJson(['sent' => true]);
        $this->hub('/bughub/notify', ['report_id' => 10, 'event' => 'reply', 'phone' => null, 'push_tokens' => ['fcm-1']])->assertOk()->assertJson(['sent' => true]);
        $this->assertSame([[['fcm-1', 'fcm-2'], 9], [['fcm-1'], 10]], $sender::$devices);
    }

    public function test_a_sender_without_devices_pushes_to_the_account_as_before(): void
    {
        $this->hub('/bughub/notify', ['report_id' => 9, 'event' => 'reply', 'phone' => '0501111111', 'push_tokens' => ['fcm-1']])->assertOk()->assertJson(['sent' => true]);
        $this->assertSame('user:7', FakeSender::$sent[0][0]);
    }

    public function test_notify_unknown_account_and_bad_signature(): void
    {
        $this->hub('/bughub/notify', ['phone' => '0599999999'])->assertOk()->assertJson(['sent' => false, 'reason' => 'no_account']);
        $this->hub('/bughub/notify', ['phone' => '0501111111'], null, 'bad')->assertStatus(401);
        $this->assertSame([], FakeSender::$sent);
    }

    public function test_log_push_and_prune(): void
    {
        BugHub::logPush(new Account('user', 1), 'x', 'ios', 'sent', 200);
        PushLog::where('account_id', '1')->update(['created_at' => now()->subDays(5)]);
        BugHub::logPush(new Account('user', 2), 'y', 'ios', 'sent', 200);
        $this->artisan('bughub:prune-pushes')->assertExitCode(0);
        $this->assertSame(1, PushLog::count());
        $this->assertSame('y', PushLog::first()->type);
    }

    public function test_log_push_never_throws_and_respects_switch(): void
    {
        config(['bughub.push_log.enabled' => false]);
        BugHub::logPush(new Account('user', 1), 'x', null, 'sent');
        $this->assertSame(0, PushLog::count());
        BugHub::logPush(null, 'x', null, 'sent');
        $this->assertSame(0, PushLog::count());
    }

    public function test_notification_events_are_logged(): void
    {
        $n = new class extends Notification {
            public function toArray($n)
            {
                return ['type' => 'trip_started'];
            }
        };
        $who = new Account('captain', 3);
        event(new NotificationSent($who, $n, 'firebase', null));
        event(new NotificationFailed($who, $n, 'firebase', ['error' => 'x']));
        event(new NotificationSent($who, $n, 'mail', null));
        $this->assertSame(['sent', 'failed'], PushLog::orderBy('id')->pluck('result')->all());
        $this->assertSame('trip_started', PushLog::first()->type);
    }
}
