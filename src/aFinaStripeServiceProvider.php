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

        // Recovery windows follow the kernel runner's lease, so they read the same setting.
        if (!$this->app->bound(StripeProvider::class)) {
            $this->app->bind(StripeProvider::class, static fn ($app) => new StripeProvider(
                null,
                (int) $app['config']->get('cms.settings.aFina.operations.lease_seconds', StripeProvider::DEFAULT_LEASE_SECONDS),
                (string) $app['config']->get('cms.settings.' . self::NAME . '.refunds.dashboard', self::defaults()['refunds']['dashboard']),
            ));
        }

        if ($this->app->resolved(ProviderRegistry::class)) {
            $register($this->app->make(ProviderRegistry::class));
        } else {
            $this->app->afterResolving(ProviderRegistry::class, $register);
        }
    }

    /** The package defaults (config/aFinaStripe.php). */
    public static function defaults(): array
    {
        return require dirname(__DIR__) . '/config/aFinaStripe.php';
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
    }
}
