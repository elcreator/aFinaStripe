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

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = ['method' => $method, 'url' => $absUrl, 'headers' => $headers, 'params' => $params];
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
