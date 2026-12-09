<?php

namespace AmirGaberDev\BugHub\Contracts;

use AmirGaberDev\BugHub\Support\Account;

/** How this project pushes to an account (the tester's «a reply» / «a status» message). */
interface PushSender
{
    /**
     * @param array $data type (`bug_report_update`), bug_report_id, status, part, summary, event
     * @return bool whether a push was handed to the provider
     */
    public function send(Account $account, array $data): bool;
}
