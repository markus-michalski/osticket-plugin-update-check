<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests\Stubs;

use Mmd\UpdateCheck\HttpClient;

/**
 * Answers every request with the same response and records the requests.
 */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{url: string, headers: list<string>}> */
    public array $requests = [];

    /** @param array{status: int, body: string}|null $response */
    public function __construct(private ?array $response)
    {
    }

    public function get(string $url, array $headers): ?array
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers];

        return $this->response;
    }
}
