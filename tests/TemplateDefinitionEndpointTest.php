<?php

namespace Keloola\KeloolaSsoAuthorize\Tests;

use Illuminate\Http\Request;
use Keloola\KeloolaSsoAuthorize\Services\KeloolaSsoService;
use Keloola\KeloolaSsoAuthorize\Templates\TemplateDefinitionProvider;
use Orchestra\Testbench\TestCase;

class TemplateDefinitionEndpointTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [\Keloola\KeloolaSsoAuthorize\KeloolaSsoAuthorizeServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('keloolauthorize.keloola_auth_sso_host', 'https://sso.example');
        $app['config']->set('keloolauthorize.keloola_auth_app_id', 1);
        $app['config']->set('keloolauthorize.templates.enabled', true);
    }

    private function mockSso(array $application): void
    {
        $service = $this->createMock(KeloolaSsoService::class);
        $service->method('user')->willReturn(json_decode(json_encode([
            'status' => 200,
            'data' => [
                'id' => 'user-1',
                'applications' => [$application],
            ],
        ])));
        $this->app->instance(KeloolaSsoService::class, $service);
    }

    public function test_endpoint_requires_sso_token_and_returns_configured_array_definitions(): void
    {
        $definition = [
            'code' => 'accounting.sales_invoice',
            'label' => 'Sales Invoice',
            'version' => 1,
            'fields' => [['name' => 'number', 'label' => 'Number', 'type' => 'text', 'required' => true]],
            'sample' => ['number' => 'INV/001'],
        ];
        config(['keloolauthorize.templates.definitions' => [$definition]]);

        $this->getJson('/api/integrations/template-definitions')->assertUnauthorized();

        $this->mockSso([
            'id' => 1,
            'default_organization' => 'org-1',
            'organizations' => [['id' => 'org-1', 'subscriptions' => [['sub_id' => 1, 'status' => 'active']]]],
        ]);

        $this->withToken('valid-token')
            ->getJson('/api/integrations/template-definitions')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['is_success' => true, 'data' => [$definition]]);
    }

    public function test_endpoint_supports_json_file_and_service_backend_apps(): void
    {
        $path = sys_get_temp_dir().'/keloola-template-defs-'.uniqid().'.json';
        $definition = [
            'code' => 'file.share_receipt',
            'label' => 'Share Receipt',
            'version' => 1,
            'fields' => [['name' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true]],
            'sample' => ['title' => 'Quarterly Report'],
        ];
        file_put_contents($path, json_encode(['data' => [$definition]]));
        try {
            config([
                'keloolauthorize.keloola_auth_app_id' => 6,
                'keloolauthorize.templates.definitions' => $path,
            ]);
            $this->mockSso([
                'id' => 6,
                'kind' => 'service_backend',
                'service_code' => 'keloola-file',
                'default_organization' => 'org-1',
                'organizations' => [[
                    'id' => 'org-1',
                    'subscriptions' => [],
                    'service_access' => ['status' => 'active', 'service_code' => 'keloola-file'],
                ]],
            ]);

            $this->withToken('file-token')
                ->getJson('/api/integrations/template-definitions')
                ->assertOk()
                ->assertJsonPath('data.0.code', 'file.share_receipt');
        } finally {
            @unlink($path);
        }
    }

    public function test_endpoint_supports_custom_provider_with_organization_context(): void
    {
        config(['keloolauthorize.templates.provider' => FakeOrgDefinitionProvider::class]);
        $this->mockSso([
            'id' => 1,
            'default_organization' => 'org-custom',
            'organizations' => [['id' => 'org-custom', 'subscriptions' => [['sub_id' => 1, 'status' => 'active']]]],
        ]);

        $this->withToken('valid-token')
            ->getJson('/api/integrations/template-definitions')
            ->assertOk()
            ->assertJsonPath('data.0.sample.org', 'org-custom');
    }
}

class FakeOrgDefinitionProvider implements TemplateDefinitionProvider
{
    public function definitions(Request $request, array $context): array
    {
        return [[
            'code' => 'accounting.custom',
            'label' => 'Custom',
            'version' => 1,
            'fields' => [['name' => 'org', 'label' => 'Org', 'type' => 'text', 'required' => true]],
            'sample' => ['org' => (string) $context['organization_id']],
        ]];
    }
}
