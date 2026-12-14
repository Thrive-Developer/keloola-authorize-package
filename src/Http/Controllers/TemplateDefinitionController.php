<?php

namespace Keloola\KeloolaSsoAuthorize\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Keloola\KeloolaSsoAuthorize\Templates\TemplateDefinitionCatalog;

class TemplateDefinitionController
{
    public function __invoke(Request $request, TemplateDefinitionCatalog $catalog): JsonResponse
    {
        $application = is_array($request->input('application')) ? $request->input('application') : [];
        $user = is_array($request->input('sso_user')) ? $request->input('sso_user') : [];
        $organizationId = is_string($application['default_organization'] ?? null)
            ? $application['default_organization']
            : null;

        return response()->json([
            'is_success' => true,
            'data' => $catalog->list($request, [
                'organization_id' => $organizationId,
                'user' => $user,
                'application' => $application,
            ]),
        ])->header('Cache-Control', 'no-store');
    }
}
