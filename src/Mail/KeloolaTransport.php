<?php

namespace Keloola\KeloolaSsoAuthorize\Mail;

use Illuminate\Support\Str;
use Keloola\KeloolaSsoAuthorize\Services\SharedMailClient;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class KeloolaTransport extends AbstractTransport
{
    public const ORGANIZATION_HEADER = 'X-Keloola-Organization';
    public const REFERENCE_HEADER = 'X-Keloola-Reference';

    public function __construct(private SharedMailClient $client)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();
        if (! $email instanceof Email) {
            throw new TransportException('Keloola requires a structured email.');
        }

        $headers = $email->getHeaders();
        $organization = $headers->get(self::ORGANIZATION_HEADER)?->getBodyAsString() ?? '';
        $reference = $headers->get(self::REFERENCE_HEADER)?->getBodyAsString() ?? '';
        if (! Str::isUuid($organization) || ! preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $reference)) {
            throw new TransportException('Set forOrganization() on a Keloola Mailable before sending or queueing.');
        }
        if ($email->getBcc() || $email->getReplyTo()) {
            throw new TransportException('Keloola API does not support BCC or Reply-To.');
        }
        $allowedHeaders = ['from', 'to', 'cc', 'subject', 'date', 'message-id', 'mime-version',
            'content-type', 'content-transfer-encoding', strtolower(self::ORGANIZATION_HEADER), strtolower(self::REFERENCE_HEADER)];
        foreach ($headers->all() as $header) {
            if (! in_array(strtolower($header->getName()), $allowedHeaders, true)) {
                throw new TransportException('Keloola API does not support custom email headers.');
            }
        }

        $addresses = static fn (array $list): array => array_map(static fn (Address $address): string => $address->getAddress(), $list);
        // Explicit envelopes (e.g. a global recipient override) must never be silently ignored.
        $expected = $addresses(array_merge($email->getTo(), $email->getCc()));
        $actual = $addresses($message->getEnvelope()->getRecipients());
        sort($expected);
        sort($actual);
        if (array_values(array_unique($expected)) !== array_values(array_unique($actual))) {
            throw new TransportException('Keloola envelope recipients must match To and CC.');
        }

        $payload = [
            'to' => $addresses($email->getTo()),
            'subject' => $email->getSubject(),
            'body_type' => $email->getHtmlBody() !== null ? 'html' : 'text',
            'body' => $email->getHtmlBody() ?? $email->getTextBody(),
        ];
        if ($email->getCc()) {
            $payload['cc'] = $addresses($email->getCc());
        }
        if ($email->getHtmlBody() !== null && $email->getTextBody() !== null) {
            $payload['text_body'] = $email->getTextBody();
        }
        foreach ($email->getAttachments() as $attachment) {
            if ($attachment->getDisposition() === 'inline') {
                throw new TransportException('Keloola API does not support inline attachments.');
            }
            $payload['attachments'][] = [
                'name' => $attachment->getFilename(),
                'mime_type' => $attachment->getMediaType().'/'.$attachment->getMediaSubtype(),
                'content_base64' => base64_encode($attachment->getBody()),
            ];
        }

        try {
            $result = $this->client->send($organization, $reference, $payload);
        } catch (\RuntimeException $exception) {
            // SDK messages are safe; avoid chaining HTTP/provider exceptions into logs.
            throw new TransportException($exception->getMessage(), (int) $exception->getCode());
        }
        if (! in_array($result['status'] ?? null, ['queued', 'sending', 'retrying', 'accepted'], true)) {
            throw new TransportException('Shared mail was not confirmed for delivery; reconcile using the same reference.');
        }
    }

    public function __toString(): string
    {
        return 'keloola';
    }
}
