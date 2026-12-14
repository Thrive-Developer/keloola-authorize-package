<?php

namespace Keloola\KeloolaSsoAuthorize\Templates;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class RenderedTemplatePdf
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $filename = 'document.pdf',
        public readonly ?string $versionId = null,
        public readonly ?string $renderId = null,
    ) {}

    public function toResponse(bool $attachment = false): Response
    {
        $disposition = $attachment ? 'attachment' : 'inline';
        $safeFilename = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $this->filename) ?: 'document.pdf';
        if (! str_ends_with(strtolower($safeFilename), '.pdf')) {
            $safeFilename .= '.pdf';
        }

        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('%s; filename="%s"', $disposition, $safeFilename),
            'Cache-Control' => 'no-store',
        ];

        if ($this->versionId !== null && $this->versionId !== '') {
            $headers['X-Template-Version'] = $this->versionId;
        }
        if ($this->renderId !== null && $this->renderId !== '') {
            $headers['X-Render-Id'] = $this->renderId;
        }

        return response($this->bytes, 200, $headers);
    }

    public function saveToDisk(string $path, ?string $disk = null): string
    {
        $storage = $disk !== null ? Storage::disk($disk) : Storage::disk();
        $storage->put($path, $this->bytes);

        return $path;
    }
}
