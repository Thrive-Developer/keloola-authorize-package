# Shared organization mail client

For Laravel `Mail::to(...)->send(...)` and queued Mailables, see [Laravel mailer integration](laravel-mailer.md). It provides the `keloola` transport and an organization-aware base Mailable, while using this same backend client/API.

SSO stores SMTP credentials and sends business email. Applications use their own service token; SMTP passwords never leave SSO through this client. Existing Mail::send and authentication behavior are unchanged until the client is explicitly called.

## Setup

Create/rotate the application's email service token in SSO Filament: Apps → Edit → Create / rotate email service token. Rotation invalidates the previous token immediately. Store the value in the backend environment only.

```dotenv
KELOOLA_AUTH_SSO_HOST=https://accounts.example.test
KELOOLA_SHARED_MAIL_TOKEN=kmail_REPLACE_WITH_TOKEN_FROM_SSO
```

If configuration was published previously, add the shared_mail configuration from the package without replacing existing application settings, then refresh the application's configuration cache.

```php
'shared_mail' => [
    'base_url' => env('KELOOLA_AUTH_SSO_HOST'),
    'token' => env('KELOOLA_SHARED_MAIL_TOKEN'),
],
```

The application must be installed with an active subscription in the selected SSO organization. Its SMTP configuration must be verified. Do not substitute a local database organization ID for the SSO organization UUID.

## Send and reconcile

```php
use Keloola\KeloolaSsoAuthorize\Services\SharedMailClient;

$client = app(SharedMailClient::class);
$message = $client->send($ssoOrganizationId, 'invoice-'.$invoice->id.'-v1', [
    'to' => [$customer->email],
    'subject' => 'Invoice '.$invoice->number,
    'body_type' => 'html',
    'body' => $renderedInvoice,
    // Optional: at most 3 attachments, each at most 2 MiB decoded.
    // 'attachments' => [['name' => 'invoice.pdf', 'mime_type' => 'application/pdf',
    //     'content_base64' => base64_encode($pdf)]],
]);

$status = $client->status($ssoOrganizationId, $message['id']);
// If the initial HTTP request timed out before its message ID was received:
$status = $client->findByReference($ssoOrganizationId, 'invoice-'.$invoice->id.'-v1');
```

202 means accepted into the SSO outbox, not delivered. States: queued, sending, retrying, accepted, failed, unknown. accepted means SMTP acceptance, not inbox delivery. unknown requires reconciliation, not blind resend. Retrying the same content with the same reference returns the existing record. Reusing that reference with different content returns 409. Never generate a new reference just to retry the same business email.

No SMTP credentials, arbitrary sender, remote attachment URLs or custom headers are accepted when sending. The organization setting controls the sender. Plain-text bodies are the default. Format and escape user-generated values when building HTML email.

The client does not retry HTTP requests automatically or log message content, SMTP credentials, or service tokens. Its RuntimeException code carries the HTTP status where available; connection failures have an uncertain outcome. A 404 from findByReference indicates that no matching record is currently visible; a retry of the original request must still use the same reference.

## One-way Accounting migration

```php
$result = $client->importSmtp($ssoOrganizationId, 'accounting-smtp-'.$legacySetting->id, [
    'host' => $legacySetting->host,
    'port' => $legacySetting->port,
    'encryption' => 'tls',
    'username' => $legacySetting->username,
    'password' => $decryptedLegacyPassword,
    'from_address' => $legacySetting->from_address,
    'from_name' => $legacySetting->from_name,
]);
```

Import is allowed only for the Accounting application. Existing SSO settings are preserved, including when the import reference is repeated. Imported settings remain unverified until checked by the organization owner/admin in SSO. Decrypt with the Accounting key before secure transfer; SSO encrypts with its own key. Never log the request. This method alone does not migrate the Accounting database or switch its sending code.

Stage and verify one organization first. Keep the legacy sender as the selected route until SMTP verification and test delivery succeed; then switch the caller to SharedMailClient and make the old settings read-only. Use one route per business event. Rollback switches the caller route; it must not replay already accepted or uncertain messages. Retain legacy settings during the agreed rollback window; remove them only through a separate reviewed cleanup.
