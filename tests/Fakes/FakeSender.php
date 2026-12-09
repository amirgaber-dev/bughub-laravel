<?php

namespace AmirGaberDev\BugHub\Tests\Fakes;

use AmirGaberDev\BugHub\Contracts\PushSender;
use AmirGaberDev\BugHub\Support\Account;

class FakeSender implements PushSender
{
    public static array $sent = [];

    public function send(Account $account, array $data): bool
    {
        self::$sent[] = [$account->type . ':' . $account->id, $data];

        return true;
    }
}
