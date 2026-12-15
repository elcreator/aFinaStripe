<?php

use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\FinanceConnectionSource;
use Elcreator\aFinaStripe\StripeProvider;

/** The connection form of Stripe: what it takes, and what it refuses before anything is stored. */
beforeEach(function () {
    $this->schema = FinanceConnectionSource::schemaOf(StripeProvider::manifestDefinition());
    $this->accepts = fn (string $key, array $values) => array_map($this->schema->field($key)->accepts(...), $values);
});

it('takes Stripe keys and ids only, and the signing secret once the connection exists', function () {
    expect(($this->accepts)('secret_key', [STRIPE_FAKE_SECRET_KEY, 'rk_' . 'live_x1', 'pk_' . 'test_x1', 'x', STRIPE_FAKE_SECRET_KEY . ' x']))->toBe([true, true, false, false, false])
        ->and(($this->accepts)('account_id', ['acct_fake', 'acct_1AbC', 'shop', 'acct_']))->toBe([true, true, false, false])
        ->and(($this->accepts)('webhook_secret', [STRIPE_FAKE_WEBHOOK_SECRET, 'secret']))->toBe([true, false])
        ->and($this->schema->field('webhook_secret')->entersAfterCreate())->toBeTrue()
        ->and($this->schema->field('secret_key')->entersAfterCreate())->toBeFalse()
        ->and($this->schema->accountField)->toBe('account_id');
})->skip(!property_exists(ProviderManifest::class, 'accountField'), 'Needs aFina 0.1.72.');

it('declares nothing an earlier aFina refuses', function () {
    $allowed = property_exists(ProviderManifest::class, 'accountField') ? ['pattern', 'after_create'] : [];

    foreach (StripeProvider::manifestDefinition()->configSchema as $field) {
        expect(array_values(array_diff(array_keys($field), ['key', 'type', 'label', 'required', 'options', 'help'], $allowed)))->toBe([]);
    }
});
