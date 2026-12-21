<?php

namespace Elcreator\aFinaStripe;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Settlement\SettlementSources;
use Elcreator\aFinaStripe\Console\StripeSettlementsCommand;
use Elcreator\aFinaStripe\Settlement\StripeSettlementSource;
use EvolutionCMS\ServiceProvider;

/**
 * Registers the Stripe provider with the aFina Finance registry. Registration
 * only stores the manifest: no network call, no connection is enabled.
 */
class aFinaStripeServiceProvider extends ServiceProvider
{
    /**
     * Manager icon: a Tabler name for 3.6 (check the installed blade-tabler-icons has it: `svg()` throws on one it
     * lacks) and Font Awesome 5 for 3.5. No menu entry uses it yet.
     */
    public const MODULE_ICON = 'tabler-brand-stripe';
    public const MODULE_ICON_FALLBACK = 'fab fa-stripe-s';

    public const NAME = 'aFinaStripe';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        // The package keeps no data-subject listeners; a disabled package registers nothing in the core.
        if (!self::enabled($this->app)) {
            return;
        }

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

        if (self::settlements($this->app)) {
            $this->app->singletonIf(StripeSettlementSource::class, static fn ($app) => new StripeSettlementSource($app->make(ConnectionRepository::class)));
            $this->callAfterResolving(SettlementSources::class, static fn (SettlementSources $sources, $app) => $sources->get(StripeProvider::ID) === null
                ? $sources->add($app->make(StripeSettlementSource::class)) : null);
        }
    }

    /** The package defaults (config/aFinaStripe.php). */
    public static function defaults(): array
    {
        return require dirname(__DIR__) . '/config/aFinaStripe.php';
    }

    /** Whether the package is on (`enabled` in config/aFinaStripe.php, env AFINASTRIPE_ENABLED). */
    public static function enabled($app): bool
    {
        return (bool) $app['config']->get('cms.settings.' . self::NAME . '.enabled', self::defaults()['enabled']);
    }

    /** Whether Stripe settlements are read (`settlements.enabled`), which takes an aFina that has them. */
    public static function settlements($app): bool
    {
        return self::enabled($app) && class_exists(SettlementSources::class)
            && (bool) $app['config']->get('cms.settings.' . self::NAME . '.settlements.enabled', self::defaults()['settlements']['enabled']);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);

        // Registered while settlements are off too: it then says what turning them on takes.
        if (self::enabled($this->app) && class_exists(SettlementSources::class)) {
            $this->commands([StripeSettlementsCommand::class]);
        }

        if (self::settlements($this->app)) {
            Schedules::daily($this->app, StripeSettlementsCommand::NAME, StripeSettlementsCommand::DAILY_AT);
        }
    }
}
