<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The ArabyHost Domain Reseller API (https://arabyhost.com/en/domain-reseller/docs/).
 *
 * Every answer is {"data": ...} when the call worked and {"error": {"code", "message", ...}} when it did not.
 */
class Registrar_Adapter_ArabyHost_Api
{
    private const BASE = 'https://panel.arabyhost.com/api/partner/v1';

    private const ATTEMPTS = 9;

    public function __construct(private readonly HttpClientInterface $http, private readonly LoggerInterface $log, private readonly string $key)
    {
    }

    /** @return array<mixed> */
    public function get(string $path, int $timeout = 30): array
    {
        return $this->call('GET', $path, null, $timeout);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    public function put(string $path, array $body): array
    {
        return $this->call('PUT', $path, $body, 45);
    }

    /**
     * Purchases wait for the registry, which can take up to a minute.
     *
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    public function post(string $path, array $body = [], int $timeout = 90): array
    {
        return $this->call('POST', $path, $body, $timeout);
    }

    /**
     * Buys a name, a transfer or a renewal once, whatever happens to the call.
     *
     * Each purchase carries a request_id and the API answers the same id with the same order, so an order that timed
     * out can be activated again without buying or charging twice. An order that failed (its charge was given back) is
     * tried again under the next id.
     *
     * @param array<string, mixed>                $body
     * @param callable(array<string, mixed>):bool $isThisOne told an order placed by an earlier call: true when it is the one being asked for
     */
    public function buy(string $path, array $body, string $seed, callable $isThisOne): void
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
            $body['request_id'] = 'fossbilling-' . substr(sha1($seed), 0, 32) . '-' . $attempt;

            try {
                $placed = $this->post($path, $body);
            } catch (Registrar_Adapter_ArabyHost_Problem $e) {
                if ($e->reason === 'order_failed') {
                    continue;
                }

                throw $e;
            }
            $pending = ($placed['order']['status'] ?? '') === 'pending';
            $placedAt = strtotime((string) ($placed['order']['created_at'] ?? ''));
            if ($placedAt !== false && $placedAt < time() - 300 && !$pending && !$isThisOne($placed)) {
                continue;
            }
            if ($pending) {
                throw new Registrar_Adapter_ArabyHost_Problem('pending', 'The registry has not answered yet. ArabyHost checks the order by itself within about 20 minutes: activate or renew this order again then. The name is never bought or charged twice.');
            }

            return;
        }

        throw new Registrar_Adapter_ArabyHost_Problem('order_failed', 'This order failed several times and every charge was given back. Look at the last error in the log, or ask ArabyHost support.');
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function call(string $method, string $path, ?array $body, int $timeout): array
    {
        $options = [
            'headers' => ['Authorization' => 'Bearer ' . $this->key, 'Accept' => 'application/json', 'Accept-Language' => 'en', 'User-Agent' => 'ArabyHost-FOSSBilling/0.9.0'],
            'timeout' => $timeout,
            'max_duration' => $timeout,
        ];
        if ($body !== null) {
            // An empty body must still be an object, not a list.
            $options['json'] = $body === [] ? new stdClass() : $body;
        }

        try {
            $response = $this->http->request($method, self::BASE . $path, $options);
            $status = $response->getStatusCode();
            $answer = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface $e) {
            $this->log->error('ArabyHost: no answer to ' . $method . ' ' . $path . ': ' . $e->getMessage());

            throw new Registrar_Adapter_ArabyHost_Problem('no_answer', 'No answer from the domain service: ' . $e->getMessage());
        }

        if ($status >= 200 && $status < 300 && is_array($answer) && is_array($answer['data'] ?? null)) {
            // Never the bodies: they hold the owner's details and transfer codes.
            $this->log->debug('ArabyHost: ' . $method . ' ' . $path . ' answered ' . $status);

            return $answer['data'];
        }
        $error = is_array($answer) && is_array($answer['error'] ?? null) ? $answer['error'] : [];
        $problem = new Registrar_Adapter_ArabyHost_Problem(
            (string) ($error['code'] ?? 'http_' . $status),
            (string) ($error['message'] ?? 'The domain service gave an answer that could not be read (HTTP ' . $status . ').'),
            $error,
        );
        $this->log->error('ArabyHost: ' . $method . ' ' . $path . ' answered ' . $status . ' ' . $problem->reason . ': ' . $problem->explain());

        throw $problem;
    }
}
