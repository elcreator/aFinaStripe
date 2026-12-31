<?php

use Carbon\Carbon;
use Elcreator\aFina\Finance\Data\PaymentCancelResult;
use Elcreator\aFina\Finance\Payments\LateCaptures;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Payments\PaymentCancellations;
use Elcreator\aFinaStripe\StripeProvider;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../Support/stripe_payment_state.php';

beforeEach(function () {
    $this->app = stripeFinanceBoot();
    $this->http = stripeFinanceHttp();
    [$this->pay, $this->cs] = stripeFinancePay();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Stripe's refusal of an expire once the session is not open. */
function cancelNotOpen(): array
{
    return stripeError('invalid_request_error', 'Only Checkout Sessions with a status in ["open"] can be expired.');
}

function cancelLedger(string $payment): array
{
    $row = stripeFinancePayment($payment);

    return [$row->status, count(stripeStateFailures()), DB::table('afina_transactions')->where('payment_id', $row->id)->count()];
}

it('expires an open session under the kernel key, once however often it is asked', function () {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->reply(stripeStateSession($this->cs, $this->pay, 'expired'));

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::CANCELED)
        ->and(stripeStateRequests())->toBe(['GET session', 'POST expire'])
        ->and($this->http->header(2, 'Idempotency-Key'))->toBe(StripeProvider::stripeIdempotencyKey(stripeStateOperation($this->pay)->idempotency_key))
        ->and($this->http->header(1, 'Idempotency-Key'))->toBeNull()
        ->and(stripeFinancePayment($this->pay)->failure_fact_id)->toBe('expired:' . $this->cs)
        ->and(stripeStateCancel($this->pay))->toBe(PaymentCancellations::CANCELED)
        ->and(stripeStateRequests())->toHaveCount(2)
        ->and(cancelLedger($this->pay))->toBe([PaymentStatus::FAILED, 1, 0]);

    // The order can be paid again, in a new session.
    [$next] = stripeFinancePay();
    expect($next)->not->toBe($this->pay)->and(stripeFinancePayment($next)->status)->toBe(PaymentStatus::PENDING);
});

it('fails the payment once when the notification comes during or after the answer', function (string $when) {
    $expired = fn () => stripeStateSession($this->cs, $this->pay, 'expired');
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->replyUsing(function () use ($when, $expired) {
        $when !== 'during' ?: stripeStateNotify('expired', $this->cs, $this->pay);

        return $expired();
    });

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::CANCELED);
    $when !== 'after' ?: expect(stripeStateNotify('expired', $this->cs, $this->pay))->toBe('accepted');

    expect(cancelLedger($this->pay))->toBe([PaymentStatus::FAILED, 1, 0]);
})->with(['during', 'after']);

it('sends nothing for a payment its notification settled before', function () {
    stripeStateNotify('expired', $this->cs, $this->pay);

    expect(fn () => stripeStateCancel($this->pay))->toThrow(\Elcreator\aFina\Payments\PaymentCancelException::class)
        ->and(stripeStateRequests())->toBe([])
        ->and(cancelLedger($this->pay))->toBe([PaymentStatus::FAILED, 1, 0]);
});

it('takes a session that expired on its own as canceled, without an expire', function () {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'expired'));

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::CANCELED)
        ->and(stripeStateRequests())->toBe(['GET session'])
        ->and(cancelLedger($this->pay))->toBe([PaymentStatus::FAILED, 1, 0]);
});

it('records the money of a session the customer paid already', function () {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'complete'))->reply(stripeStateIntent());

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::CAPTURED)
        ->and(stripeStateNotify('capture', $this->cs, $this->pay))->toBe('accepted')
        ->and(stripeStateRequests())->toBe(['GET session', 'GET intent'])
        ->and(cancelLedger($this->pay))->toBe([PaymentStatus::CAPTURED, 0, 1])
        ->and(stripeCaptures())->toHaveCount(1);
});

it('answers by the new state when the session closes between the read and the expire', function (string $state, string $answer, array $ledger) {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->replyUsing(function () use ($state) {
        $state !== 'complete' ?: stripeStateNotify('capture', $this->cs, $this->pay);

        return cancelNotOpen();
    }, 400)->reply(stripeStateSession($this->cs, $this->pay, $state));
    $state !== 'complete' ?: $this->http->reply(stripeStateIntent());

    expect(stripeStateCancel($this->pay))->toBe($answer)
        ->and(cancelLedger($this->pay))->toBe($ledger);
})->with([
    'the customer pays' => ['complete', PaymentCancellations::CAPTURED, [PaymentStatus::CAPTURED, 0, 1]],
    'it expires' => ['expired', PaymentCancellations::CANCELED, [PaymentStatus::FAILED, 1, 0]],
]);

it('can be tried again when a refused expire cannot be explained by a second read', function (bool $readable) {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->reply(cancelNotOpen(), 400);
    $readable ? $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open')) : $this->http->timeout();

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::UNKNOWN)
        ->and(stripeStateOperation($this->pay)->state)->toBe(OperationState::PENDING->value);
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->reply(stripeStateSession($this->cs, $this->pay, 'expired'));

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::CANCELED)
        ->and(cancelLedger($this->pay))->toBe([PaymentStatus::FAILED, 1, 0]);
})->with(['still open' => true, 'read failed' => false]);

it('finds an expire that timed out but landed by the scheduled lookup, and by a repeated click', function (string $by) {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->timeout();

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::UNKNOWN)
        ->and(stripeStateOperation($this->pay)->state)->toBe(OperationState::UNKNOWN->value)
        ->and(cancelLedger($this->pay))->toBe([PaymentStatus::PENDING, 0, 0]);
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'expired'));
    $by === 'poll' ? expect(stripeStatePoll())->toBe(1) : expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::CANCELED);

    expect(stripeStateNotify('expired', $this->cs, $this->pay))->toBe('accepted')
        ->and(array_count_values(stripeStateRequests()))->toBe(['GET session' => 2, 'POST expire' => 1])
        ->and(cancelLedger($this->pay))->toBe([PaymentStatus::FAILED, 1, 0]);
})->with(['poll', 'click']);

it('never sends a timed out expire again: the session stays payable until it is paid or Stripe expires it', function (string $end, array $ledger) {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->timeout()
        ->reply(stripeStateSession($this->cs, $this->pay, 'open'))->reply(stripeStateSession($this->cs, $this->pay, 'open'))
        ->reply(stripeStateSession($this->cs, $this->pay, $end));
    $end !== 'complete' ?: $this->http->reply(stripeStateIntent());

    expect([stripeStateCancel($this->pay), stripeStateCancel($this->pay), stripeStatePoll(), stripeStatePoll()])
        ->toBe([PaymentCancellations::UNKNOWN, PaymentCancellations::UNKNOWN, 0, 1])
        ->and(array_count_values(stripeStateRequests())['POST expire'])->toBe(1)
        ->and(cancelLedger($this->pay))->toBe($ledger);
})->with(['expires' => ['expired', [PaymentStatus::FAILED, 1, 0]], 'paid' => ['complete', [PaymentStatus::CAPTURED, 0, 1]]]);

it('sends a capture notified after the cancel to the late capture review', function () {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->reply(stripeStateSession($this->cs, $this->pay, 'expired'));
    stripeStateCancel($this->pay);
    stripeStateNotify('capture', $this->cs, $this->pay);

    expect(cancelLedger($this->pay))->toBe([PaymentStatus::CAPTURED, 1, 1])
        ->and((new LateCaptures())->openCount())->toBe(1);
});

it('sends nothing while a SEPA debit is processing or awaits its webhook, and takes its failure as final', function (string $paid, string $intent, string $answer, ?string $error) {
    [$pay, $cs] = stripeFinancePay('1100', 12500, 'sepa_debit');
    $this->http->reply(stripeStateSession($cs, $pay, 'complete', ['payment_status' => $paid, 'allowed_payment_method_types' => ['sepa_debit']]))
        ->reply(stripeStateIntent($intent, 'sepa_debit'));

    expect(stripeStateCancel($pay))->toBe($answer)
        ->and(stripeStateRequests())->toBe(['GET session', 'GET intent'])
        ->and(stripeStateOperation($pay)->state)->toBe($error === null ? OperationState::SUCCEEDED->value : OperationState::PENDING->value)
        ->and((string) stripeStateOperation($pay)->last_error)->toBe($error === null ? '' : 'OperationNotSentException: ' . $error)
        ->and(cancelLedger($pay))->toBe([$error === null ? PaymentStatus::FAILED : PaymentStatus::PENDING, $error === null ? 1 : 0, 0]);
})->with([
    'processing' => ['unpaid', 'processing', PaymentCancellations::UNKNOWN, 'payment_processing'],
    'paid' => ['paid', 'succeeded', PaymentCancellations::UNKNOWN, 'delayed_payment_awaits_webhook'],
    'failed' => ['unpaid', 'requires_payment_method', PaymentCancellations::FAILED, null],
]);

it('can be tried again after a read that failed or a refusal before anything happened', function (array $replies, int $requests, string $code) {
    foreach ($replies as $reply) {
        match (true) {
            $reply === 'open' => $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open')),
            $reply === 'timeout' => $this->http->timeout('timeout with ' . STRIPE_FAKE_SECRET_KEY),
            default => $this->http->reply(stripeError('invalid_request_error', 'Refused: ' . STRIPE_FAKE_SECRET_KEY, $reply === 404 ? 'resource_missing' : null), $reply),
        };
    }

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::UNKNOWN)
        ->and(stripeStateRequests())->toHaveCount($requests)
        ->and(stripeStateOperation($this->pay))->toMatchArray(['state' => OperationState::PENDING->value, 'last_error' => 'OperationNotSentException: ' . $code])
        ->and(cancelLedger($this->pay))->toBe([PaymentStatus::PENDING, 0, 0]);
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'))->reply(stripeStateSession($this->cs, $this->pay, 'expired'));

    expect(stripeStateCancel($this->pay))->toBe(PaymentCancellations::CANCELED);
})->with([
    'key without read' => [[403], 1, 'permission_missing'],
    'key without write' => [['open', 403], 2, 'permission_missing'],
    'network error on the read' => [['timeout'], 1, 'connection_error'],
    'server error on the read' => [[500], 1, 'stripe_retryable'],
    'no such session' => [[404], 1, 'resource_missing'],
    'key revoked before the expire' => [['open', 401], 2, 'key_refused'],
    'rate limit on the expire' => [['open', 429], 2, 'stripe_retryable'],
]);

it('is unknown when the expire may have landed', function (?int $status, array $body) {
    $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open'));
    $status === null ? $this->http->timeout() : $this->http->reply($body, $status);

    expect($this->app->make(StripeProvider::class)->cancelPayment(stripeStateRequest($this->pay), 'key-1')->status)->toBe(PaymentCancelResult::UNKNOWN)
        ->and(stripeStateRequests())->toBe(['GET session', 'POST expire']);
})->with([
    'timeout' => [null, []],
    'server error' => [500, ['error' => ['type' => 'api_error', 'message' => 'x']]],
    'same key in use' => [409, ['error' => ['type' => 'idempotency_error', 'message' => 'x']]],
    'answer without a status' => [200, ['id' => 'cs_test_x', 'object' => 'checkout.session']],
    'answer about another session' => [200, ['id' => 'cs_test_x', 'object' => 'checkout.session', 'status' => 'expired', 'mode' => 'payment', 'livemode' => false]],
]);

it('never touches a checkout or payment that is not this one-time payment', function (array $row, ?array $session, string $secret, string $code) {
    $session === null ?: $this->http->reply(stripeStateSession($this->cs, $this->pay, 'open', $session));
    $provider = $this->app->make(StripeProvider::class);

    expect(fn () => $provider->cancelPayment(stripeStateRequest($this->pay, $row, null, $secret), 'key-1'))->toThrow(OperationNotSentException::class, $code)
        ->and(stripeStateRequests())->toBe($session === null ? [] : ['GET session']);
})->with([
    'subscription checkout' => [[], ['mode' => 'subscription'], STRIPE_FAKE_SECRET_KEY, 'checkout_mismatch'],
    'invoice payment' => [['remote_payment_id' => 'pi_3Invoice'], null, STRIPE_FAKE_SECRET_KEY, 'unsupported_remote_id'],
    'session of another payment' => [[], ['metadata' => ['afina_payment_id' => 'other']], STRIPE_FAKE_SECRET_KEY, 'checkout_mismatch'],
    'key of the other mode' => [[], null, 'sk_' . 'live_fake_0123456789abcdef', 'environment_mismatch'],
    'other connection' => [['connection_id' => 'other'], null, STRIPE_FAKE_SECRET_KEY, 'account_mismatch'],
    'no key' => [[], null, '', 'missing_credentials'],
]);
