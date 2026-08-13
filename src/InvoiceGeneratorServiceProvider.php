<?php

declare(strict_types=1);

namespace Crmleaf\Payroll\Tools\InvoiceGenerator;

use Crmleaf\Payroll\Calculators\InvoiceGenerator;
use Crmleaf\Payroll\Tools\InvoiceGenerator\Documents\InvoiceGeneratorDocument;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

/**
 * Registers Invoice Generator with a Laravel application.
 *
 * Everything this provider adds is either inert or off by default: the
 * calculator binding, one Blade component and a set of publishable paths. The
 * HTTP route is opt-in through `config('invoice-generator.route.enabled')`, because a
 * package that installs a public URL into your application without being asked
 * is a package that has made a routing decision on your behalf.
 */
final class InvoiceGeneratorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/invoice-generator.php', 'invoice-generator');

        // A singleton because the calculator is stateless and its rate
        // repository parses the statutory tables once per process.
        $this->app->singleton(InvoiceGenerator::class, static fn (): InvoiceGenerator => new InvoiceGenerator());

        $this->app->bind(InvoiceGeneratorDocument::class, static fn (): InvoiceGeneratorDocument => new InvoiceGeneratorDocument());
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'invoice-generator');

        // One component per tool: resources/views/components/invoice-generator.blade.php,
        // written as <x-crmleaf::invoice-generator />. Every tool registers the same
        // 'crmleaf' prefix, so fifteen independently installed packages share one
        // component namespace instead of contributing fifteen aliases.
        Blade::anonymousComponentPath(__DIR__.'/../resources/views/components', 'crmleaf');

        if ($this->routeEnabled()) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/invoice-generator.php' => config_path('invoice-generator.php'),
            ], 'invoice-generator-config');

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/invoice-generator'),
            ], 'invoice-generator-views');

            $this->publishes([
                __DIR__.'/../resources/assets' => public_path('vendor/invoice-generator'),
            ], 'invoice-generator-assets');
        }
    }

    /**
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [
            InvoiceGenerator::class,
            InvoiceGeneratorDocument::class,
        ];
    }

    private function routeEnabled(): bool
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $this->app->make('config');

        return (bool) $config->get('invoice-generator.route.enabled', false);
    }
}
