<?php

namespace Keloola\KeloolaSsoAuthorize\Tests;

use Illuminate\Support\Facades\Http;
use Keloola\KeloolaSsoAuthorize\KeloolaSsoAuthorizeServiceProvider;
use Keloola\KeloolaSsoAuthorize\Services\SharedMailClient;
use Orchestra\Testbench\TestCase;

class SharedMailClientTest extends TestCase
{
    protected function getPackageProviders($app) { return [KeloolaSsoAuthorizeServiceProvider::class]; }

    public function test_send_and_status_use_backend_service_credentials_and_preserve_reference(): void
    {
        config(['keloolauthorize.shared_mail.base_url' => 'https://accounts.example.test',
            'keloolauthorize.shared_mail.token' => 'kmail_'.str_repeat('a', 64)]);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['data' => ['id' => '01234567-1234-4123-8123-0123456789ab', 'status' => 'queued']], 202)]);
        $org = '01234567-1234-4123-8123-0123456789ab';
        $client = new SharedMailClient;
        $result = $client->send($org, 'invoice-42-v1', ['to' => ['customer@example.test'], 'subject' => 'Invoice', 'body' => 'Hello']);
        $this->assertSame('queued', $result['status']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer kmail_'.str_repeat('a', 64))
            && $request['idempotency_key'] === 'invoice-42-v1' && $request->url() === 'https://accounts.example.test/api/mail/organizations/'.$org.'/messages');
        $client->findByReference($org, 'invoice-42-v1');
        $client->status($org, $result['id']);
        Http::assertSentCount(3);
    }

    public function test_errors_never_expose_response_content_or_retry_automatically(): void
    {
        config(['keloolauthorize.shared_mail.base_url' => 'https://accounts.example.test',
            'keloolauthorize.shared_mail.token' => 'kmail_'.str_repeat('b', 64)]);
        Http::fake(['*' => Http::response(['message' => 'sensitive body'], 403)]);
        try {
            (new SharedMailClient)->send('01234567-1234-4123-8123-0123456789ab', 'invoice-42', ['to' => ['c@example.test'], 'subject' => 'Invoice', 'body' => 'Hello']);
            $this->fail('Expected denied request.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(403, $exception->getCode());
            $this->assertStringNotContainsString('sensitive body', $exception->getMessage());
            Http::assertSentCount(1);
        }
    }

    public function test_missing_token_and_invalid_reference_do_not_make_requests(): void
    {
        Http::fake();
        $this->expectException(\InvalidArgumentException::class);
        (new SharedMailClient)->findByReference('01234567-1234-4123-8123-0123456789ab', '../private');
    }
}
