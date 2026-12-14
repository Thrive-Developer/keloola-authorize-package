<?php

/*
 * You can place your custom package configuration in here.
 */
return [
    'shared_mail' => [
        'base_url' => env('KELOOLA_AUTH_SSO_HOST'),
        'token' => env('KELOOLA_SHARED_MAIL_TOKEN'),
    ],
    // Disabled by default: existing installations expose no new routes.
    'integration' => [
        'enabled' => env('KELOOLA_SSO_INTEGRATION_ENABLED', false),
        'prefix' => 'api/integrations/sso',
        'secret' => env('KELOOLA_SSO_INTEGRATION_SECRET'),
        'clock_skew_seconds' => 300,
        'cache_store' => env('KELOOLA_SSO_INTEGRATION_CACHE_STORE'),
        'handler' => \Keloola\KeloolaSsoAuthorize\Integration\DatabaseIntegrationHandler::class,
        // Stable numeric IDs. Add the app's actual permission catalog here.
        'permissions' => [],
        // array (default) or spatie; Spatie uses permission.models.permission.
        'permission_source' => env('KELOOLA_SSO_PERMISSION_SOURCE', 'array'),
        'spatie' => [
            'guard_name' => env('KELOOLA_SSO_PERMISSION_GUARD', 'web'),
            // Optional custom column/accessor; standard Spatie has no group column.
            'group_attribute' => null,
        ],
    ],
    // Disabled by default: enable in apps that expose document definitions to Keloola Templates.
    'templates' => [
        'enabled' => env('KELOOLA_TEMPLATES_DEFINITIONS_ENABLED', false),
        'base_url' => env('KELOOLA_TEMPLATES_URL', ''),
        'timeout' => (int) env('KELOOLA_TEMPLATES_TIMEOUT', 30),
        'app_id' => env('KELOOLA_TEMPLATES_SOURCE_APP_ID'),
        'prefix' => 'api/integrations',
        'path' => 'template-definitions',
        // Array of definitions or path to a JSON file containing definitions.
        'definitions' => [],
        // Optional class implementing Keloola\KeloolaSsoAuthorize\Templates\TemplateDefinitionProvider.
        'provider' => null,
    ],


    'keloola_auth_app_id'               => env('KELOOLA_AUTH_APP_ID',''),
    'keloola_auth_sso_host'             => env('KELOOLA_AUTH_SSO_HOST','https://accounts.keloola.xyz'),
    'keloola_auth_cache_expired'        => env('KELOOLA_AUTH_CACHE_EXPIRED',3600), // Per secound
    'keloola_auth_accounting_host'      => env('KELOOLA_AUTH_ACCOUNTING_HOST','https://api-accounting.keloola.xyz'),
    'keloola_auth_accounting_encrypt'   => env('KELOOLA_AUTH_ACCOUNTING_ENCRYPT',false),
    'keloola_auth_accounting_app_key'   => env('KELOOLA_AUTH_ACCOUNTING_APP_KEY',''),
];