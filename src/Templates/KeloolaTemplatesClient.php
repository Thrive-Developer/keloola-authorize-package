<?php

namespace Keloola\KeloolaSsoAuthorize\Templates;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reusable HTTP client for consumer applications integrating with Keloola Templates.
 */
class KeloolaTemplatesClient
{
    public const OPTION_PREFIX = 'kt:';

    public static function encodeOption(string $templateId): string
    {
        return self::OPTION_PREFIX.$templateId;
    }

    public static function isTemplateOption(mixed $value): bool
    {
        if (! is_string($value) || ! str_starts_with($value, self::OPTION_PREFIX)) {
            return false;
        }

        return Str::isUuid(substr($value, strlen(self::OPTION_PREFIX)));
    }

    public static function decodeOption(mixed $value): ?string
    {
        if (! self::isTemplateOption($value)) {
            return null;
        }

        return substr((string) $value, strlen(self::OPTION_PREFIX));
    }

    /**
     * Reusable Laravel validation rule accepting Keloola Templates options ("kt:<uuid>")
     * and optionally legacy enum values during transition.
     *
     * @param  array<int, string>  $allowedLegacyValues
     */
    public static function optionRule(array $allowedLegacyValues = []): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail) use ($allowedLegacyValues): void {
            if (self::isTemplateOption($value)) {
                return;
            }
            if (is_string($value) && in_array($value, $allowedLegacyValues, true)) {
                return;
            }
            $fail("The {$attribute} must be a valid template identifier.");
        };
    }

    public function isConfigured(): bool
    {
        return $this->resolveBaseUrl() !== null && $this->resolveAppId() !== '';
    }

    /**
     * List templates in Keloola Templates for the given organization and current application.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listTemplates(
        string $organizationId,
        string $token,
        ?string $documentType = null,
        bool $publishedOnly = true,
    ): array {
        $base = $this->requireBaseUrl();
        $headers = $this->headers($organizationId, $token);

        try {
            $templatesResponse = Http::withHeaders($headers)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout($this->timeout())
                ->get($base.'/api/templates');
        } catch (ConnectionException $exception) {
            throw new \RuntimeException('Keloola Templates service unavailable.', 503, $exception);
        }

        if (! $templatesResponse->successful()) {
            throw new \RuntimeException(
                'Keloola Templates list failed (HTTP '.$templatesResponse->status().').',
                $templatesResponse->status(),
            );
        }

        $rows = $templatesResponse->json('data');
        if (! is_array($rows)) {
            return [];
        }

        $defaultsByType = [];
        try {
            $defaultsResponse = Http::withHeaders($headers)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout($this->timeout())
                ->get($base.'/api/defaults');
            if ($defaultsResponse->successful() && is_array($defaultsResponse->json('data'))) {
                foreach ($defaultsResponse->json('data') as $entry) {
                    if (is_array($entry) && is_string($entry['document_type'] ?? null) && is_string($entry['template_id'] ?? null)) {
                        $defaultsByType[$entry['document_type']] = $entry['template_id'];
                    }
                }
            }
        } catch (ConnectionException) {
            // Defaults are advisory; keep returning templates if defaults lookup times out.
        }

        $filtered = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null)) {
                continue;
            }
            $rowType = (string) ($row['documentType'] ?? '');
            if ($documentType !== null && $rowType !== $documentType) {
                continue;
            }
            $publishedVersionId = is_string($row['publishedVersionId'] ?? null) && $row['publishedVersionId'] !== ''
                ? $row['publishedVersionId']
                : null;
            if ($publishedOnly && $publishedVersionId === null) {
                continue;
            }

            $isDefault = ($defaultsByType[$rowType] ?? null) === $row['id'];
            $filtered[] = [
                'id' => $row['id'],
                'name' => (string) ($row['name'] ?? $row['id']),
                'document_type' => $rowType,
                'paper' => (string) ($row['paper'] ?? 'A4'),
                'published_version_id' => $publishedVersionId,
                'is_default' => $isDefault,
                'option_value' => self::encodeOption($row['id']),
            ];
        }

        usort($filtered, static function (array $a, array $b): int {
            if ($a['is_default'] !== $b['is_default']) {
                return $a['is_default'] ? -1 : 1;
            }

            return strcasecmp($a['name'], $b['name']);
        });

        return $filtered;
    }

    public function defaultTemplateId(string $organizationId, string $token, string $documentType): ?string
    {
        $templates = $this->listTemplates($organizationId, $token, $documentType, true);

        return $templates[0]['id'] ?? null;
    }

    /**
     * Render a published template into a PDF binary using Keloola Templates.
     *
     * @param  array<string, mixed>  $document
     */
    public function render(
        string $organizationId,
        string $token,
        string $templateId,
        array $document,
        string $idempotencyKey,
        ?string $versionId = null,
        ?string $filename = null,
    ): RenderedTemplatePdf {
        if (! Str::isUuid($templateId)) {
            throw new \InvalidArgumentException('Invalid template ID.');
        }
        $this->validateIdempotencyKey($idempotencyKey);

        $base = $this->requireBaseUrl();
        $headers = $this->headers($organizationId, $token) + [
            'Idempotency-Key' => $idempotencyKey,
            'Accept' => 'application/pdf',
        ];

        $payload = [
            'templateId' => $templateId,
            'document' => $document,
        ];
        if ($versionId !== null && $versionId !== '') {
            $payload['versionId'] = $versionId;
        }

        try {
            $response = Http::withHeaders($headers)
                ->asJson()
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout($this->timeout())
                ->post($base.'/api/render', $payload);
        } catch (ConnectionException $exception) {
            throw new \RuntimeException('Keloola Templates render unavailable.', 503, $exception);
        }

        if (! $response->successful()) {
            $message = $response->json('message');
            throw new \RuntimeException(
                is_string($message) && $message !== ''
                    ? $message
                    : 'Keloola Templates render failed (HTTP '.$response->status().').',
                $response->status(),
            );
        }

        $bytes = $response->body();
        if (! str_starts_with($bytes, '%PDF-')) {
            throw new \RuntimeException('Keloola Templates did not return a valid PDF document.', 502);
        }

        $resolvedFilename = $filename ?? $this->extractFilename($response->header('Content-Disposition')) ?? 'document.pdf';

        return new RenderedTemplatePdf(
            bytes: $bytes,
            filename: $resolvedFilename,
            versionId: $response->header('X-Template-Version') ?: null,
            renderId: $response->header('X-Render-Id') ?: null,
        );
    }

    /**
     * Render a published template and store the PDF directly on the configured disk.
     *
     * @param  array<string, mixed>  $document
     */
    public function renderToStorage(
        string $organizationId,
        string $token,
        string $templateId,
        array $document,
        string $idempotencyKey,
        string $path,
        ?string $disk = null,
        ?string $versionId = null,
        ?string $filename = null,
    ): RenderedTemplatePdf {
        $pdf = $this->render($organizationId, $token, $templateId, $document, $idempotencyKey, $versionId, $filename);
        $pdf->saveToDisk($path, $disk);

        return $pdf;
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $organizationId, string $token): array
    {
        if (! Str::isUuid($organizationId)) {
            throw new \InvalidArgumentException('Invalid organization ID.');
        }
        if (trim($token) === '') {
            throw new \InvalidArgumentException('SSO bearer token is required.');
        }
        $appId = $this->resolveAppId();
        if ($appId === '') {
            throw new \LogicException('Configure keloolauthorize.keloola_auth_app_id for Keloola Templates.');
        }

        return [
            'Authorization' => 'Bearer '.$token,
            'X-Organization-Id' => $organizationId,
            'X-Application-Id' => $appId,
        ];
    }

    private function resolveBaseUrl(): ?string
    {
        $base = rtrim((string) config('keloolauthorize.templates.base_url', ''), '/');
        if ($base === '') {
            return null;
        }
        $url = parse_url($base);
        if (
            ! $url
            || empty($url['host'])
            || ! in_array($url['scheme'] ?? '', ['https', 'http'], true)
            || (app()->environment('production') && ($url['scheme'] ?? '') !== 'https')
            || isset($url['user'])
            || isset($url['pass'])
            || isset($url['query'])
            || isset($url['fragment'])
        ) {
            return null;
        }

        return $base;
    }

    private function requireBaseUrl(): string
    {
        $base = $this->resolveBaseUrl();
        if ($base === null) {
            throw new \LogicException('Configure a valid keloolauthorize.templates.base_url.');
        }

        return $base;
    }

    private function resolveAppId(): string
    {
        $override = config('keloolauthorize.templates.app_id');
        if ($override !== null && $override !== '') {
            return (string) $override;
        }

        return (string) config('keloolauthorize.keloola_auth_app_id', '');
    }

    private function timeout(): int
    {
        $timeout = (int) config('keloolauthorize.templates.timeout', 30);

        return max(5, min(120, $timeout));
    }

    private function validateIdempotencyKey(string $key): void
    {
        if (strlen($key) < 1 || strlen($key) > 128 || ! preg_match('/^[a-zA-Z0-9_.:-]+$/D', $key)) {
            throw new \InvalidArgumentException('Invalid idempotency key.');
        }
    }

    private function extractFilename(?string $disposition): ?string
    {
        if (! is_string($disposition) || $disposition === '') {
            return null;
        }
        if (preg_match('/filename="?([^";]+)"?/i', $disposition, $matches) === 1) {
            return basename(trim($matches[1]));
        }

        return null;
    }
}
