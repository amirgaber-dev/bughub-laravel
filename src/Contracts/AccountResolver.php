<?php

namespace AmirGaberDev\BugHub\Contracts;

use AmirGaberDev\BugHub\Support\Account;

/** Maps a phone or a model to the project's account and its state. */
interface AccountResolver
{
    /**
     * The account that owns this phone (the tester's number is matched by its last digits).
     *
     * @param bool $other the number is the «other party» of the report (a customer names his captain): the project may prefer the other app's accounts
     */
    public function findByPhone(string $phone, ?string $app = null, bool $other = false): ?Account;

    /** The account behind a notifiable (a model), or null when it is not a tracked account (an admin, a guest). */
    public function identify(object $notifiable): ?Account;

    /** An account by its type and id, or null. */
    public function find(string $type, int|string $id): ?Account;
}
