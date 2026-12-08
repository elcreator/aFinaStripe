<?php

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

/** Obviously fake credentials; never use real ones in tests. */
const STRIPE_FAKE_SECRET_KEY = 'sk_test_fake_0123456789abcdef';
const STRIPE_FAKE_WEBHOOK_SECRET = 'whsec_fake_0123456789abcdef';

/** A fresh container with in-memory SQLite built by aFina's migrations. */
function stripeBoot(): Container
{
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    $files = glob(AFINASTRIPE_AFINA_PATH . '/database/migrations/*.php') ?: [];
    sort($files);
    // Each require of a migration declares a new anonymous class that is never freed: load each once.
    static $migrations = [];

    foreach ($files as $file) {
        ($migrations[$file] ??= require $file)->up();
    }

    return $container;
}

require __DIR__ . '/Support/FakeStripeHttp.php';
