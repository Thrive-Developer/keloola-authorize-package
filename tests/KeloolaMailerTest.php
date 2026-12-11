<?php

namespace Keloola\KeloolaSsoAuthorize\Tests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Keloola\KeloolaSsoAuthorize\KeloolaSsoAuthorizeServiceProvider;
use Keloola\KeloolaSsoAuthorize\Mail\Mailable;
use Orchestra\Testbench\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;

class KeloolaMailerTest extends TestCase
{
    private const ORG_A = '01234567-1234-4123-8123-0123456789ab';
    private const ORG_B = '01234567-1234-4123-8123-0123456789ac';

    protected function getPackageProviders($app) { return [KeloolaSsoAuthorizeServiceProvider::class]; }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mail.default' => 'keloola',
            'mail.from.address' => 'app@example.test',
            'keloolauthorize.shared_mail.base_url' => 'https://accounts.example.test',
            'keloolauthorize.shared_mail.token' => 'kmail_'.str_repeat('a', 64),
        ]);
        $this->fakeHttp(['*' => Http::response(['data' => ['id' => self::ORG_A, 'status' => 'queued']], 202)]);
    }

    private function fakeHttp(array $responses): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake($responses);
    }

    private function invoice(): PurchaseInvoiceEmail
    {
        return (new PurchaseInvoiceEmail)->forOrganization(self::ORG_A)->withMailReference('purchase-invoice-42-v1');
    }

    public function test_default_mailer_preserves_html_cc_alternative_text_and_binary_attachment(): void
    {
        $mail = $this->invoice()->attachData("%PDF\0binary", 'invoice.pdf', ['mime' => 'application/pdf']);
        $mail->withSymfonyMessage(fn ($email) => $email->text('Plain invoice'));
        Mail::to('customer@example.test')->cc('finance@example.test')->send($mail);

        Http::assertSent(fn ($request) => $request->url() === 'https://accounts.example.test/api/mail/organizations/'.self::ORG_A.'/messages'
            && $request->hasHeader('Authorization', 'Bearer kmail_'.str_repeat('a', 64))
            && $request['idempotency_key'] === 'purchase-invoice-42-v1'
            && $request['to'] === ['customer@example.test']
            && $request['cc'] === ['finance@example.test']
            && $request['body_type'] === 'html'
            && $request['body'] === '<p>Invoice</p>'
            && $request['text_body'] === 'Plain invoice'
            && base64_decode($request['attachments'][0]['content_base64']) === "%PDF\0binary"
            && $request['attachments'][0]['mime_type'] === 'application/pdf'
            && ! isset($request['from_address']) && ! isset($request['headers']));
        Http::assertSentCount(1);
    }

    public function test_real_queue_payload_retains_organization_and_generated_reference_across_retries(): void
    {
        Queue::fake();
        Mail::to('customer@example.test')->queue((new PurchaseInvoiceEmail)->forOrganization(self::ORG_A));
        $serialized = null;
        Queue::assertPushed(SendQueuedMailable::class, function ($job) use (&$serialized) {
            $serialized = serialize($job);
            return true;
        });
        $this->assertIsString($serialized);
        Http::assertNothingSent();
        // Two executions from the same original queue payload must share a reference.
        unserialize($serialized)->handle(app(Factory::class));
        unserialize($serialized)->handle(app(Factory::class));
        $requests = Http::recorded();
        $this->assertSame($requests[0][0]['idempotency_key'], $requests[1][0]['idempotency_key']);
        $this->assertSame($requests[0][0]->url(), $requests[1][0]->url());
        $this->assertStringContainsString(self::ORG_A, $requests[0][0]->url());
    }

    public function test_worker_does_not_reuse_organization_from_a_previous_message(): void
    {
        Mail::to('a@example.test')->send($this->invoice());
        Mail::to('b@example.test')->send((new PurchaseInvoiceEmail)->forOrganization(self::ORG_B));
        $requests = Http::recorded();
        $this->assertStringContainsString(self::ORG_A, $requests[0][0]->url());
        $this->assertStringContainsString(self::ORG_B, $requests[1][0]->url());
        try {
            Mail::to('c@example.test')->send(new PurchaseInvoiceEmail);
            $this->fail('Missing organization must fail.');
        } catch (TransportException $exception) {
            $this->assertStringContainsString('forOrganization', $exception->getMessage());
        }
        Http::assertSentCount(2);
    }

    public function test_plain_laravel_mailable_cannot_silently_use_another_organization(): void
    {
        $this->expectException(TransportException::class);
        try {
            Mail::to('customer@example.test')->send((new \Illuminate\Mail\Mailable)->subject('Hello')->html('Hello'));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_invalid_context_and_business_reference_fail_before_http(): void
    {
        foreach (['organization' => '42', 'reference' => '../invalid'] as $type => $value) {
            try {
                $type === 'organization' ? $this->invoice()->forOrganization($value) : $this->invoice()->withMailReference($value);
                $this->fail('Expected validation failure.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_unsupported_email_features_fail_without_sending_partial_content(): void
    {
        foreach (['bcc', 'replyTo', 'inline', 'header'] as $feature) {
            $mail = $this->invoice();
            if ($feature === 'inline') {
                $mail->withSymfonyMessage(fn ($email) => $email->embed('image', 'logo.png', 'image/png'));
            } elseif ($feature === 'header') {
                $mail->withSymfonyMessage(fn ($email) => $email->getHeaders()->addTextHeader('X-Custom', 'value'));
            } else {
                $mail->{$feature}('hidden@example.test');
            }
            try {
                Mail::to('customer@example.test')->send($mail);
                $this->fail('Unsupported feature must fail.');
            } catch (TransportException $exception) {
                $this->assertStringContainsString('does not support', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_api_errors_are_safe_and_do_not_retry_or_fallback(): void
    {
        $this->fakeHttp(['*' => Http::response(['message' => 'provider secret'], 403)]);
        try {
            Mail::to('customer@example.test')->send($this->invoice());
            $this->fail('Expected API rejection.');
        } catch (TransportException $exception) {
            $this->assertSame(403, $exception->getCode());
            $this->assertStringNotContainsString('provider secret', $exception->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_timeout_retries_reuse_reference_from_serialized_mail(): void
    {
        $serialized = serialize($this->invoice()->to('customer@example.test'));
        $this->fakeHttp(['*' => Http::failedConnection()]);
        try {
            Mail::send(unserialize($serialized));
            $this->fail('Expected uncertain HTTP outcome.');
        } catch (TransportException $exception) {
            $this->assertStringContainsString('same reference', $exception->getMessage());
        }
        $this->fakeHttp(['*' => Http::response(['data' => ['id' => self::ORG_A, 'status' => 'queued']], 202)]);
        Mail::send(unserialize($serialized));
        Http::assertSent(fn ($request) => $request['idempotency_key'] === 'purchase-invoice-42-v1');
    }

    public function test_plain_text_email_is_sent_without_html_conversion(): void
    {
        $mail = $this->invoice()->withSymfonyMessage(fn ($email) => $email->html(null)->text('Plain invoice'));
        Mail::to('customer@example.test')->send($mail);
        Http::assertSent(fn ($request) => $request['body_type'] === 'text' && $request['body'] === 'Plain invoice');
    }

    public function test_existing_failed_or_uncertain_message_is_not_reported_as_success(): void
    {
        foreach (['failed', 'unknown'] as $status) {
            $this->fakeHttp(['*' => Http::response(['data' => ['id' => self::ORG_A, 'status' => $status]], 202)]);
            try {
                Mail::to('customer@example.test')->send($this->invoice());
                $this->fail('Expected non-successful delivery state.');
            } catch (TransportException $exception) {
                $this->assertStringContainsString('reconcile', $exception->getMessage());
            }
            Http::assertSentCount(1);
        }
    }
}

class PurchaseInvoiceEmail extends Mailable
{
    use Queueable;

    public function build()
    {
        return $this->subject('Purchase invoice')->html('<p>Invoice</p>');
    }
}
