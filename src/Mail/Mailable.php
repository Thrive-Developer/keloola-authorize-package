<?php

namespace Keloola\KeloolaSsoAuthorize\Mail;

use Illuminate\Mail\Mailable as LaravelMailable;
use Illuminate\Support\Str;

abstract class Mailable extends LaravelMailable
{
    protected ?string $ssoOrganizationId = null;

    protected ?string $sharedMailReference = null;

    public function forOrganization(string $organizationId): static
    {
        if (! Str::isUuid($organizationId)) {
            throw new \InvalidArgumentException('Use a valid SSO organization UUID.');
        }

        $this->ssoOrganizationId = $organizationId;
        $this->sharedMailReference ??= (string) Str::uuid();

        return $this;
    }

    public function withMailReference(string $reference): static
    {
        if (! preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $reference)) {
            throw new \InvalidArgumentException('Invalid shared mail reference.');
        }

        $this->sharedMailReference = $reference;

        return $this;
    }

    protected function runCallbacks($message)
    {
        parent::runCallbacks($message);

        // No closure is stored on the Mailable: queue serialization retains only data.
        $headers = $message->getSymfonyMessage()->getHeaders();
        $headers->remove(KeloolaTransport::ORGANIZATION_HEADER);
        $headers->remove(KeloolaTransport::REFERENCE_HEADER);
        if ($this->ssoOrganizationId !== null && $this->sharedMailReference !== null) {
            $headers->addTextHeader(KeloolaTransport::ORGANIZATION_HEADER, $this->ssoOrganizationId);
            $headers->addTextHeader(KeloolaTransport::REFERENCE_HEADER, $this->sharedMailReference);
        }

        return $this;
    }
}
