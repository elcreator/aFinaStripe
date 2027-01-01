<?php

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFinaStripe\StripeProvider;

it('names the webhook events of docs/webhooks.md for the connection page', function () {
    $events = (new StripeProvider(new FakeStripeHttp()))->webhookEvents($this->createStub(ConnectionInterface::class));
    $page = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/webhooks.md');

    expect($events)->toBe(array_values(array_unique($events)))
        ->and(array_filter($events, static fn (string $event) => !str_contains($page, str_starts_with($event, 'customer.subscription.') ? '`' . ($event === 'customer.subscription.created' ? $event : substr($event, 21)) . '`' : '`' . $event . '`')))->toBe([]);

    // Every event of the page that changes something is named.
    preg_match_all('/^\| (`[^|]+)\|(?! nothing: no money)/m', $page, $rows);
    preg_match_all('/`((?:checkout|payment_intent|refund|charge|invoice)\.[a-z_.]+)`/', implode(' ', $rows[1]), $named);
    expect(array_diff($named[1], $events))->toBe([]);
});
