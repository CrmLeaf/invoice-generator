<?php

declare(strict_types=1);

use Crmleaf\Payroll\Tools\InvoiceGenerator\Http\Controllers\InvoiceGeneratorController;
use Illuminate\Support\Facades\Route;

/*
 * Loaded by InvoiceGeneratorServiceProvider only when config('invoice-generator.route.enabled')
 * is true, so requiring the package never adds a URL on its own.
 */

/** @var \Illuminate\Contracts\Config\Repository $config */
$config = app('config');

Route::middleware((array) $config->get('invoice-generator.route.middleware', ['web']))
    ->prefix((string) $config->get('invoice-generator.route.prefix', 'tools'))
    ->group(static function () use ($config): void {
        Route::match(['get', 'post'], '/invoice-generator', InvoiceGeneratorController::class)
            ->name((string) $config->get('invoice-generator.route.name', 'invoice-generator'));
    });
