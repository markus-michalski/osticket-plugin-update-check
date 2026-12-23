<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

/**
 * Sends HTTP GET requests.
 */
interface HttpClient
{
    /**
     * @param list<string> $headers Complete header lines, e.g. "Accept: application/json"
     * @return array{status: int, body: string}|null Null if no complete response was received
     */
    public function get(string $url, array $headers): ?array;
}
