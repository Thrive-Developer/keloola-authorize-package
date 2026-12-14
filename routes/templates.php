<?php

use Illuminate\Support\Facades\Route;
use Keloola\KeloolaSsoAuthorize\Http\Controllers\TemplateDefinitionController;
use Keloola\KeloolaSsoAuthorize\Http\Middleware\KeloolaAuthMiddleware;

Route::prefix(trim((string) config('keloolauthorize.templates.prefix', 'api/integrations'), '/'))
    ->middleware([KeloolaAuthMiddleware::class])
    ->group(function () {
        $path = trim((string) config('keloolauthorize.templates.path', 'template-definitions'), '/');
        Route::get($path, TemplateDefinitionController::class)
            ->name('keloola.templates.definitions');
    });
