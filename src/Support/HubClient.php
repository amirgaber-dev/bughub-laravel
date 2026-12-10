<?php

namespace AmirGaberDev\BugHub\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** This server's calls to the hub's `api/server/v1`, signed with the server key. */
class HubClient
{
    public function __construct(private int $timeout = 8)
    {
    }

    public function configured(): bool
    {
        return config('bughub.hub_url') && config('bughub.project') && config('bughub.server_key');
    }

    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path . ($query ? '?' . http_build_query($query) : ''), '');
    }

    public function post(string $path, array $payload = []): array
    {
        return $this->send('POST', $path, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** The hub's absolute address of something it returned as a relative path (a signed file URL). */
    public function absolute(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return preg_match('#^https?://#', $path) ? $path : rtrim((string) config('bughub.hub_url'), '/') . '/' . ltrim($path, '/');
    }

    private function send(string $method, string $path, string $body): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('BugHub is not configured (BUGHUB_URL, BUGHUB_PROJECT, BUGHUB_SERVER_KEY).');
        }
        $uri = '/api/server/v1/' . ltrim($path, '/');
        $ts = (string) time();
        $headers = [
            'X-BugHub-Project'   => config('bughub.project'),
            'X-BugHub-Timestamp' => $ts,
            'X-BugHub-Signature' => Signature::forRequest($ts, $method, $uri, $body, (string) config('bughub.server_key')),
        ];
        $url = rtrim((string) config('bughub.hub_url'), '/') . $uri;
        $req = Http::timeout($this->timeout)->withOptions(['connect_timeout' => min(2, $this->timeout)])->acceptJson()->withHeaders($headers);
        /** @var Response $response */
        $response = $method === 'GET' ? $req->get($url) : $req->withBody($body, 'application/json')->post($url);
        if (! $response->successful()) {
            throw new RuntimeException('Hub answered HTTP ' . $response->status() . ': ' . mb_substr((string) $response->json('message', ''), 0, 200), $response->status());
        }

        return (array) $response->json();
    }
}
