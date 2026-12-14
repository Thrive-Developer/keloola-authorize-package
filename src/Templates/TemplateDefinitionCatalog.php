<?php

namespace Keloola\KeloolaSsoAuthorize\Templates;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;

class TemplateDefinitionCatalog
{
    public function __construct(private Container $container) {}

    /**
     * Convenience wrapper to list definitions outside an HTTP controller context.
     *
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function all(?Request $request = null, array $context = []): array
    {
        return $this->list($request ?? Request::create('/'), $context);
    }

    /**
     * @param  array{organization_id: ?string, user: array<string, mixed>, application: array<string, mixed>}  $context
     * @return array<int, array<string, mixed>>
     */
    public function list(Request $request, array $context = []): array
    {
        $providerClass = config('keloolauthorize.templates.provider');
        if (is_string($providerClass) && $providerClass !== '') {
            $provider = $this->container->make($providerClass);
            if (! $provider instanceof TemplateDefinitionProvider) {
                throw new InvalidArgumentException('Configured template definition provider must implement TemplateDefinitionProvider.');
            }

            return $this->normalize($provider->definitions($request, $context));
        }

        $source = config('keloolauthorize.templates.definitions', []);
        if (is_string($source) && $source !== '') {
            if (! is_file($source) || ! is_readable($source)) {
                throw new InvalidArgumentException('Configured template definitions JSON file does not exist or is not readable.');
            }
            $decoded = json_decode((string) file_get_contents($source), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new InvalidArgumentException('Template definitions JSON file must decode to a list of definitions.');
            }

            return $this->normalize(isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : $decoded);
        }

        if (! is_array($source)) {
            throw new InvalidArgumentException('Template definitions config must be an array or path to a JSON file.');
        }

        return $this->normalize($source);
    }

    /**
     * @param  array<mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private function normalize(array $items): array
    {
        if (isset($items['code'], $items['fields'])) {
            $items = [$items];
        }

        $normalized = [];
        foreach ($items as $item) {
            if (! is_array($item)
                || ! is_string($item['code'] ?? null) || $item['code'] === ''
                || ! is_string($item['label'] ?? null) || $item['label'] === ''
                || ! is_int($item['version'] ?? null) || $item['version'] < 1
                || ! is_array($item['fields'] ?? null) || $item['fields'] === []
                || ! is_array($item['sample'] ?? null)) {
                throw new InvalidArgumentException('Invalid template document definition entry.');
            }

            $normalized[] = [
                'code' => $item['code'],
                'label' => $item['label'],
                'version' => $item['version'],
                'fields' => array_values($item['fields']),
                'sample' => $item['sample'],
            ];
        }

        return $normalized;
    }
}
