<?php

use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Contracts\PaymentProviderInterface;
use Elcreator\aFina\Finance\Contracts\WebhookPaymentProvider;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFinaStripe\StripeApi;
use Elcreator\aFinaStripe\StripeProvider;
use Elcreator\aFinaStripe\aFinaStripeServiceProvider;

beforeEach(function () {
    $this->app = stripeBoot();
    $this->app->singleton(ProviderRegistry::class);
});

it('registers the provider through the Finance registry without instantiating it', function () {
    (new aFinaStripeServiceProvider($this->app))->register();
    $registry = $this->app->make(ProviderRegistry::class);

    expect($registry->has('stripe'))->toBeTrue()
        ->and($registry->manifest('stripe')->package)->toBe('elcreator/afinastripe')
        ->and($registry->provider('stripe'))->toBeInstanceOf(StripeProvider::class)
        ->and($registry->webhookProvider('stripe'))->toBeInstanceOf(WebhookPaymentProvider::class)
        ->and($registry->provider('stripe'))->toBeInstanceOf(PaymentProviderInterface::class);
});

it('builds the provider with the kernel operation lease, keeping a binding made earlier', function () {
    $lease = static fn (StripeProvider $p): int => (new ReflectionProperty(StripeProvider::class, 'leaseSeconds'))->getValue($p);
    (new aFinaStripeServiceProvider($this->app))->register();
    $default = $this->app->make(StripeProvider::class);

    $this->app['config']->set('cms.settings.aFina.operations.lease_seconds', 900);
    $configured = $this->app->make(StripeProvider::class);

    $kept = new StripeProvider(null, 42);
    $this->app->instance(StripeProvider::class, $kept);
    (new aFinaStripeServiceProvider($this->app))->register();

    expect($lease($default))->toBe(StripeProvider::DEFAULT_LEASE_SECONDS)
        ->and($lease($configured))->toBe(900)
        ->and($this->app->make(StripeProvider::class))->toBe($kept);
});

it('builds the provider with the Dashboard refund setting of the site', function () {
    (new aFinaStripeServiceProvider($this->app))->register();
    $default = $this->app->make(StripeProvider::class)->dashboardRefunds();
    $this->app['config']->set('cms.settings.aFinaStripe.refunds.dashboard', 'manual');

    expect($default)->toBe(StripeProvider::DASHBOARD_WEBHOOK)
        ->and($this->app->make(StripeProvider::class)->dashboardRefunds())->toBe(StripeProvider::DASHBOARD_MANUAL);
});

it('registers when the registry was already resolved, and only once', function () {
    $registry = $this->app->make(ProviderRegistry::class);
    $provider = new aFinaStripeServiceProvider($this->app);
    $provider->register();
    $provider->register();

    expect($registry->has('stripe'))->toBeTrue()->and($registry->all())->toHaveCount(1);
});

it('declares create, webhooks, refunds and recurring, no capture, cancel or authorize', function () {
    $manifest = StripeProvider::manifestDefinition();

    expect($manifest->capabilities)->toBe([ProviderManifest::CAPABILITY_CREATE, ProviderManifest::CAPABILITY_WEBHOOKS, ProviderManifest::CAPABILITY_REFUND,
        ProviderManifest::CAPABILITY_RECURRING])
        ->and($manifest->supportsRecurring())->toBeTrue()
        ->and($manifest->has('capture'))->toBeFalse()
        ->and($manifest->has('refund'))->toBeTrue()
        ->and($manifest->limits[ProviderManifest::LIMIT_PARTIAL_REFUND])->toBeTrue()
        ->and($manifest->has('cancel'))->toBeFalse()
        ->and($manifest->has('authorize'))->toBeFalse()
        ->and($manifest->webhookAuth)->toBe('signature')
        ->and($manifest->apiVersions)->toBe([StripeApi::API_VERSION]);

    // cancel() is RecurringProvider's subscription cancel, not a payment cancel.
    expect(array_intersect(['authorize', 'capture'], get_class_methods(StripeProvider::class)))->toBe([])
        ->and((string) (new ReflectionMethod(StripeProvider::class, 'cancel'))->getParameters()[0]->getType())
        ->toBe(\Elcreator\aFina\Finance\Data\SubscriptionRequest::class);
});

it('declares the connection schema with encrypted secrets', function () {
    $manifest = StripeProvider::manifestDefinition();
    $keys = array_column($manifest->configSchema, 'key');

    expect($keys)->toBe(['secret_key', 'webhook_secret', 'account_id', 'environment'])
        ->and($manifest->secretKeys())->toBe(StripeProvider::SECRET_FIELDS)
        ->and(array_column($manifest->configSchema, 'options', 'key')['environment'])->toBe(['test', 'live']);
});

it('pins the Stripe SDK major and API version', function () {
    $composer = json_decode(file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);

    expect($composer['require']['stripe/stripe-php'])->toBe('^' . StripeApi::SDK_MAJOR . '.1')
        ->and($composer['license'])->toBe('GPL-3.0-or-later')
        ->and(StripeApi::API_VERSION)->toMatch('/^\d{4}-\d{2}-\d{2}\.[a-z]+$/');

    if (class_exists(\Stripe\Util\ApiVersion::class)) {
        expect((int) explode('.', \Stripe\Stripe::VERSION)[0])->toBe(StripeApi::SDK_MAJOR);
    }
});

it('requires the aFina kernel that shows the webhook events of a connection (0.1.101 or later), still taking the dev-main path checkout', function () {
    $composer = json_decode(file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);
    $constraint = $composer['require']['elcreator/afina'];

    expect(\Composer\Semver\Semver::satisfies('0.1.100', $constraint))->toBeFalse()
        ->and(\Composer\Semver\Semver::satisfies('0.1.100.0', $constraint))->toBeFalse()
        ->and(\Composer\Semver\Semver::satisfies('0.1.101', $constraint))->toBeTrue()
        ->and(\Composer\Semver\Semver::satisfies('0.1.102', $constraint))->toBeTrue()
        ->and(\Composer\Semver\Semver::satisfies('0.2.0', $constraint))->toBeFalse()
        ->and(\Composer\Semver\Semver::satisfies('dev-main', $constraint))->toBeTrue();
});

it('keeps secrets out of masked output, health and notifications', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $connection = $repo->upsert(new ConnectionChange('stripe', 'payment', 'test', 'acct_fake', 'active', ['environment' => 'test']));
    $connection = $repo->replaceCredentials($connection->id(), 0, [
        'secret_key' => STRIPE_FAKE_SECRET_KEY,
        'webhook_secret' => STRIPE_FAKE_WEBHOOK_SECRET,
    ]);

    $http = (new FakeStripeHttp())->reply(stripeError('invalid_request_error', 'Invalid API Key provided: ' . STRIPE_FAKE_SECRET_KEY), 401);
    $health = (new StripeProvider($http, connections: $repo))->health($connection);
    $dump = json_encode([$connection->toArray(), $health->toArray()]);
    $masked = SecretMask::fields($repo->credentials($connection->id()), StripeProvider::SECRET_FIELDS);

    expect($dump)->not->toContain(STRIPE_FAKE_SECRET_KEY)->not->toContain(STRIPE_FAKE_WEBHOOK_SECRET)
        ->and($masked['secret_key'])->toBe(SecretMask::MASK)
        ->and($masked['webhook_secret'])->toBe(SecretMask::MASK)
        ->and(SecretMask::scrub('Invalid key ' . STRIPE_FAKE_SECRET_KEY, array_values($repo->credentials($connection->id()))))->not->toContain(STRIPE_FAKE_SECRET_KEY);
});

it('fails create and webhook stubs closed without echoing secrets', function () {
    $repo = new ConnectionRepository(new Crypt(Crypt::generateKey()));
    $connection = $repo->upsert(new ConnectionChange('stripe', 'payment', 'test', 'acct_fake', 'active'));
    $credentials = new \Elcreator\aFina\Finance\Data\ScopedCredentials(static fn () => ['webhook_secret' => STRIPE_FAKE_WEBHOOK_SECRET]);
    $request = new \Elcreator\aFina\Finance\Data\WebhookRequest($connection, '{}', ['stripe-signature' => 't=1,v1=00'], new DateTimeImmutable(), $credentials);

    try {
        (new StripeProvider())->verify($request);
        $message = '';
    } catch (\Elcreator\aFina\Finance\Webhooks\WebhookVerificationException $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toBe('')->not->toContain(STRIPE_FAKE_WEBHOOK_SECRET)
        ->and(var_export($request, true))->not->toContain(STRIPE_FAKE_WEBHOOK_SECRET);
});

it('leaves aFina working without this package: the registry has no stripe', function () {
    $registry = $this->app->make(ProviderRegistry::class);
    $registry->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);

    expect($registry->has('stripe'))->toBeFalse()
        ->and(array_map(fn ($m) => $m->id, $registry->all()))->toBe(['mock'])
        ->and($registry->webhookProvider('stripe'))->toBeNull()
        ->and(fn () => $registry->provider('stripe'))->toThrow(\Elcreator\aFina\Finance\ProviderException::class, 'not available');

    // The kernel never references this package.
    $kernel = '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AFINASTRIPE_AFINA_PATH . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        $kernel .= file_get_contents($file->getPathname());
    }
    expect($kernel)->not->toContain('aFinaStripe');
});

it('registers nothing in the Finance registry when the package is disabled', function () {
    $this->app['config']->set('cms.settings.aFinaStripe.enabled', false);
    (new aFinaStripeServiceProvider($this->app))->register();

    expect($this->app->make(ProviderRegistry::class)->has('stripe'))->toBeFalse()
        ->and($this->app->bound(StripeProvider::class))->toBeFalse();
});

it('is enabled by default and registers when enabled is true', function () {
    expect(aFinaStripeServiceProvider::defaults()['enabled'])->toBeTrue();
    $this->app['config']->set('cms.settings.aFinaStripe.enabled', true);
    (new aFinaStripeServiceProvider($this->app))->register();

    expect($this->app->make(ProviderRegistry::class)->has('stripe'))->toBeTrue();
});
