<?php

namespace AmirGaberDev\BugHub\Tests\Fakes;

use AmirGaberDev\BugHub\Contracts\AccountResolver;
use AmirGaberDev\BugHub\Support\Account;
use AmirGaberDev\BugHub\Support\Phone;

class FakeResolver implements AccountResolver
{
    public static array $people = [
        '0501111111' => ['user', 7, 'Sara'],
        '0502222222' => ['captain', 9, 'Omar'],
    ];

    public function findByPhone(string $phone, ?string $app = null, bool $other = false): ?Account
    {
        foreach (self::$people as $p => [$type, $id, $name]) {
            if (Phone::tail($p) === Phone::tail($phone)) {
                return new Account($type, $id, $name, $p, ['online' => true]);
            }
        }

        return null;
    }

    public function identify(object $notifiable): ?Account
    {
        return $notifiable instanceof Account ? $notifiable : (isset($notifiable->bh_type) ? new Account($notifiable->bh_type, $notifiable->id) : null);
    }

    public function find(string $type, int|string $id): ?Account
    {
        return new Account($type, $id);
    }
}
