<?php

namespace Keloola\KeloolaSsoAuthorize\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Backend-only client. No SMTP credentials are fetched or cached. Requests are never automatically retried. */
class SharedMailClient
{
    public function send(string $organizationId, string $reference, array $message): array
    {
        $this->reference($reference);
        return $this->request('POST', $organizationId, '/messages', array_merge($message, ['idempotency_key' => $reference]));
    }

    public function status(string $organizationId, string $messageId): array
    {
        if (! Str::isUuid($messageId)) { throw new \InvalidArgumentException('Invalid message ID.'); }
        return $this->request('GET', $organizationId, '/messages/'.$messageId);
    }

    public function findByReference(string $organizationId, string $reference): array
    {
        $this->reference($reference);
        return $this->request('GET', $organizationId, '/messages/by-reference/'.rawurlencode($reference));
    }

    /** Optional one-way Accounting migration. Existing SSO configurations are preserved. */
    public function importSmtp(string $organizationId, string $reference, array $settings): array
    {
        $this->reference($reference);
        return $this->request('POST', $organizationId, '/smtp/import', array_merge($settings, ['source_reference' => $reference]), true);
    }

    private function reference(string $reference): void
    {
        if (strlen($reference) > 128 || ! preg_match('/^[a-zA-Z0-9_.:-]+$/D', $reference)) {
            throw new \InvalidArgumentException('Invalid mail reference.');
        }
    }

    private function request(string $method, string $organizationId, string $path, array $body = [], bool $envelope = false): array
    {
        $base = rtrim((string) config('keloolauthorize.shared_mail.base_url', config('keloolauthorize.keloola_auth_sso_host')), '/');
        $token = (string) config('keloolauthorize.shared_mail.token');
        $url = parse_url($base);
        if (! Str::isUuid($organizationId) || ! $url || empty($url['host']) || ! in_array($url['scheme'] ?? '', ['https', 'http'], true)
            || (app()->environment('production') && $url['scheme'] !== 'https')
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || ! preg_match('/^kmail_[a-f0-9]{64}$/D', $token)) {
            throw new \LogicException('Configure the shared mail SSO URL, application token and organization ID.');
        }
        try {
            $response = Http::withToken($token)->acceptJson()->asJson()->withoutRedirecting()
                ->connectTimeout(3)->timeout(15)->send($method, $base.'/api/mail/organizations/'.$organizationId.$path,
                    $method === 'GET' ? [] : ['json' => $body]);
        } catch (ConnectionException $exception) {
            throw new \RuntimeException('Shared mail response unavailable; reconcile using the same reference before retrying.');
        }
        if (! $response->successful()) {
            // Intentionally omit response bodies, request content and service credentials.
            throw new \RuntimeException('Shared mail request failed (HTTP '.$response->status().').', $response->status());
        }
        $data = $response->json();
        if (! is_array($data) || ! is_array($data['data'] ?? null)) {
            throw new \RuntimeException('Invalid shared mail response.');
        }
        return $envelope ? $data : $data['data'];
    }
}
