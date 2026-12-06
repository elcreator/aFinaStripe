<?php

namespace Elcreator\aFinaStripe;

use Elcreator\aFina\Finance\ProviderRegistry;
use EvolutionCMS\ServiceProvider;

/**
 * Registers the Stripe provider with the aFina Finance registry. Registration
 * only stores the manifest: no network call, no connection is enabled.
 */
class aFinaStripeServiceProvider extends ServiceProvider
{
    public const NAME = 'aFinaStripe';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $register = static function (ProviderRegistry $registry): void {
            if (!$registry->has(StripeProvider::ID)) {
                $registry->registerProvider(StripeProvider::manifestDefinition(), StripeProvider::class);
            }
        };

        if ($this->app->resolved(ProviderRegistry::class)) {
            $register($this->app->make(ProviderRegistry::class));
        } else {
            $this->app->afterResolving(ProviderRegistry::class, $register);
        }
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
    }
}
