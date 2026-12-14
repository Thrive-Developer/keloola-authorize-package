<?php

namespace Keloola\KeloolaSsoAuthorize\Templates;

use Illuminate\Http\Request;

interface TemplateDefinitionProvider
{
    /**
     * Return document template definitions available for the authenticated user/organization context.
     *
     * @param  array{organization_id: ?string, user: array<string, mixed>, application: array<string, mixed>}  $context
     * @return array<int, array<string, mixed>>
     */
    public function definitions(Request $request, array $context): array;
}
