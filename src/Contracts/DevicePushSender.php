<?php

namespace AmirGaberDev\BugHub\Contracts;

/**
 * A PushSender that can also push to devices by their push tokens: the ones a tester activated from their invite, which
 * may have nobody signed in. Without it a reply goes to the account of the report's phone.
 */
interface DevicePushSender extends PushSender
{
    /**
     * @param string[] $tokens the devices' push tokens, as the app gave them to the SDK
     * @param array $data type (`bug_report_update`), bug_report_id, status, part, summary, event
     * @return bool whether a push was handed to the provider
     */
    public function sendToDevices(array $tokens, array $data): bool;
}
