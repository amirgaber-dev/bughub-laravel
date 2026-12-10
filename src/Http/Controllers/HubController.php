<?php

namespace AmirGaberDev\BugHub\Http\Controllers;

use AmirGaberDev\BugHub\BugHub;
use AmirGaberDev\BugHub\Contracts\DevicePushSender;
use AmirGaberDev\BugHub\Support\Enricher;
use AmirGaberDev\BugHub\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

/** The hub's two calls (signed): enrich a report, notify a tester. */
class HubController extends Controller
{
    public function enrich(Request $request, Enricher $enricher): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $enricher->enrich($request->json()->all())]);
    }

    public function notify(Request $request): JsonResponse
    {
        $in = $request->json()->all();
        $sender = BugHub::pushSender();
        $data = [
            'type'          => 'bug_report_update',
            'event'         => (string) ($in['event'] ?? ''),
            'bug_report_id' => $in['report_id'] ?? null,
            'status'        => $in['status'] ?? null,
            'part'          => $in['part'] ?? null,
            'summary'       => Str::limit((string) ($in['summary'] ?? ''), 140),
        ];
        // the devices the tester activated, with or without someone signed in on them
        $tokens = array_values(array_unique(array_filter((array) ($in['push_tokens'] ?? []), fn ($t) => is_string($t) && $t !== '')));
        if ($tokens && $sender instanceof DevicePushSender) {
            return $this->push(fn () => $sender->sendToDevices(array_slice($tokens, 0, 20), $data));
        }
        $phone = (string) ($in['phone'] ?? '');
        $resolver = BugHub::resolver();
        if (! $resolver || ! $sender || Phone::tail($phone) === '') {
            return response()->json(['ok' => true, 'sent' => false, 'reason' => ! $sender ? 'no_push_sender' : 'no_phone']);
        }
        $account = $resolver->findByPhone($phone, $in['app'] ?? null);
        if (! $account) {
            return response()->json(['ok' => true, 'sent' => false, 'reason' => 'no_account']);
        }

        return $this->push(fn () => $sender->send($account, $data));
    }

    private function push(\Closure $send): JsonResponse
    {
        try {
            $sent = $send();
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => 'push failed'], 502);
        }

        return response()->json(['ok' => true, 'sent' => (bool) $sent]);
    }
}
