<?php

namespace Keloola\KeloolaSsoAuthorize\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Keloola\KeloolaSsoAuthorize\KeloolaSsoAuthorizeServiceProvider;
use Keloola\KeloolaSsoAuthorize\Templates\KeloolaTemplatesClient;
use Orchestra\Testbench\TestCase;

class KeloolaTemplatesClientTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [KeloolaSsoAuthorizeServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'keloolauthorize.keloola_auth_app_id' => '1',
            'keloolauthorize.templates.base_url' => 'https://templates.example.test',
            'keloolauthorize.templates.timeout' => 15,
        ]);
    }

    public function test_option_helpers_encode_validate_and_decode_uuids(): void
    {
        $uuid = (string) Str::uuid();
        $option = KeloolaTemplatesClient::encodeOption($uuid);

        $this->assertSame('kt:'.$uuid, $option);
        $this->assertTrue(KeloolaTemplatesClient::isTemplateOption($option));
        $this->assertSame($uuid, KeloolaTemplatesClient::decodeOption($option));
        $this->assertFalse(KeloolaTemplatesClient::isTemplateOption('template_1'));
        $this->assertFalse(KeloolaTemplatesClient::isTemplateOption('kt:not-a-uuid'));
        $this->assertNull(KeloolaTemplatesClient::decodeOption('template_1'));
    }

    public function test_list_templates_filters_published_by_type_and_sorts_default_first(): void
    {
        $orgId = (string) Str::uuid();
        $tplA = (string) Str::uuid();
        $tplB = (string) Str::uuid();
        $tplDraft = (string) Str::uuid();
        $tplOther = (string) Str::uuid();

        Http::preventStrayRequests();
        Http::fake([
            'https://templates.example.test/api/templates' => Http::response([
                'data' => [
                    ['id' => $tplA, 'name' => 'Alpha Invoice', 'documentType' => 'accounting.sales_invoice', 'paper' => 'A4', 'publishedVersionId' => (string) Str::uuid()],
                    ['id' => $tplB, 'name' => 'Default Invoice', 'documentType' => 'accounting.sales_invoice', 'paper' => 'A5-landscape', 'publishedVersionId' => (string) Str::uuid()],
                    ['id' => $tplDraft, 'name' => 'Draft Invoice', 'documentType' => 'accounting.sales_invoice', 'paper' => 'A4', 'publishedVersionId' => null],
                    ['id' => $tplOther, 'name' => 'Quote', 'documentType' => 'accounting.sales_quote', 'paper' => 'A4', 'publishedVersionId' => (string) Str::uuid()],
                ],
            ], 200),
            'https://templates.example.test/api/defaults' => Http::response([
                'data' => [
                    ['document_type' => 'accounting.sales_invoice', 'template_id' => $tplB],
                ],
            ], 200),
        ]);

        $client = new KeloolaTemplatesClient;
        $this->assertTrue($client->isConfigured());

        $list = $client->listTemplates($orgId, 'user-sso-token', 'accounting.sales_invoice');

        $this->assertCount(2, $list);
        $this->assertSame($tplB, $list[0]['id']);
        $this->assertTrue($list[0]['is_default']);
        $this->assertSame('kt:'.$tplB, $list[0]['option_value']);
        $this->assertSame($tplA, $list[1]['id']);
        $this->assertFalse($list[1]['is_default']);

        Http::assertSent(function ($request) use ($orgId) {
            return $request->url() === 'https://templates.example.test/api/templates'
                && $request->hasHeader('Authorization', 'Bearer user-sso-token')
                && $request->hasHeader('X-Organization-Id', $orgId)
                && $request->hasHeader('X-Application-Id', '1');
        });
    }

    public function test_render_and_render_to_storage_return_pdf_with_headers(): void
    {
        Storage::fake('local');

        $orgId = (string) Str::uuid();
        $tplId = (string) Str::uuid();
        $versionId = (string) Str::uuid();
        $renderId = (string) Str::uuid();

        Http::preventStrayRequests();
        Http::fake([
            'https://templates.example.test/api/render' => Http::response(
                "%PDF-1.4\n%fake-pdf-body",
                200,
                [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="INV_2026_001.pdf"',
                    'X-Template-Version' => $versionId,
                    'X-Render-Id' => $renderId,
                ],
            ),
        ]);

        $client = new KeloolaTemplatesClient;
        $pdf = $client->renderToStorage(
            organizationId: $orgId,
            token: 'user-sso-token',
            templateId: $tplId,
            document: ['number' => 'INV/2026/001'],
            idempotencyKey: 'accounting-inv-1',
            path: 'mail-attachments/inv-1.pdf',
            disk: 'local',
        );

        $this->assertStringStartsWith('%PDF-', $pdf->bytes);
        $this->assertSame('INV_2026_001.pdf', $pdf->filename);
        $this->assertSame($versionId, $pdf->versionId);
        $this->assertSame($renderId, $pdf->renderId);
        Storage::disk('local')->assertExists('mail-attachments/inv-1.pdf');

        $response = $pdf->toResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame($versionId, $response->headers->get('X-Template-Version'));
        $this->assertSame($renderId, $response->headers->get('X-Render-Id'));
    }
}
