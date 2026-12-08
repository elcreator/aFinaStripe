<?php

use Carbon\Carbon;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;

/** Offline Stripe HTTP client: replays queued synthetic, documented-shape responses and records every request. */
class FakeStripeHttp implements ClientInterface
{
    /** @var list<array{method: string, url: string, headers: list<string>, params: array}> */
    public array $requests = [];

    /** @var list<array{int, array, array}|\Throwable|\Closure> */
    private array $queue = [];

    /** @param array<string, string|null> $headers response headers; Date defaults to the test clock, null leaves it out */
    public function reply(array $body, int $status = 200, array $headers = []): self
    {
        $this->queue[] = [$status, $body, $headers];

        return $this;
    }

    /** A response built while the request is in flight, e.g. to deliver a webhook before Stripe answers. */
    public function replyUsing(\Closure $body, int $status = 200): self
    {
        $this->queue[] = static fn () => [$status, $body()];

        return $this;
    }

    private function refundRead(string $method, string $path): ?array
    {
        $head = $this->queue[0] ?? null;
        $object = is_array($head) ? ($head[1]['object'] ?? null) : null;

        if ($this->refundReads === null || $method !== 'get') {
            return null;
        }

        if (preg_match('#^/v1/payment_intents/(pi_[A-Za-z0-9_]+)$#', $path, $m) && $object !== 'payment_intent') {
            return ['id' => $m[1], 'object' => 'payment_intent', 'livemode' => false, 'status' => 'succeeded', 'currency' => 'eur',
                'amount' => $this->refundReads, 'amount_received' => $this->refundReads, 'metadata' => []];
        }

        return $path === '/v1/refunds' && $object !== 'list' ? ['object' => 'list', 'url' => '/v1/refunds', 'has_more' => false, 'data' => []] : null;
    }

    public function pending(): int
    {
        return count($this->queue);
    }

    /** A network failure after the request was sent, as cURL reports a timeout. */
    public function timeout(string $message = 'Operation timed out after 80000 milliseconds'): self
    {
        $this->queue[] = new ApiConnectionException($message);

        return $this;
    }

    /**
     * Off when null. Otherwise the amount a PaymentIntent received, answered (with no refunds) to the reads refund()
     * makes before its POST, whenever the next queued reply is not such a read itself: a PaymentIntent, or a list.
     */
    public ?int $refundReads = null;

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = ['method' => $method, 'url' => $absUrl, 'headers' => $headers, 'params' => $params];
        $auto = $this->refundRead($method, (string) parse_url($absUrl, PHP_URL_PATH));

        if ($auto !== null) {
            return [json_encode($auto), 200, ['Date' => gmdate(DATE_RFC7231, Carbon::now()->getTimestamp())]];
        }
        $next = array_shift($this->queue) ?? throw new \LogicException('Unexpected Stripe request: ' . $method . ' ' . $absUrl);

        if ($next instanceof \Throwable) {
            throw $next;
        }

        if ($next instanceof \Closure) {
            $next = $next();
        }

        $headers = array_filter(($next[2] ?? []) + ['Date' => gmdate(DATE_RFC7231, Carbon::now()->getTimestamp())], static fn ($v) => $v !== null);

        return [json_encode($next[1]), $next[0], $headers];
    }

    public function header(int $index, string $name): ?string
    {
        foreach ($this->requests[$index]['headers'] as $line) {
            if (stripos($line, $name . ':') === 0) {
                return trim(substr($line, strlen($name) + 1));
            }
        }

        return null;
    }
}

function stripeSession(array $over = []): array
{
    return $over + [
        'id' => 'cs_test_a1B2c3', 'object' => 'checkout.session', 'livemode' => false, 'mode' => 'payment',
        'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null,
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_a1B2c3', 'metadata' => [],
    ];
}

function stripeError(string $type, string $message, ?string $code = null): array
{
    return ['error' => ['type' => $type, 'message' => $message] + ($code !== null ? ['code' => $code] : [])];
}
