<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

/**
 * Sends HTTP requests with cURL. Requires ext-curl.
 */
class CurlHttpClient implements HttpClient
{
    private const TIMEOUT = 5;

    public function get(string $url, array $headers): ?array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return is_string($body) ? ['status' => $status, 'body' => $body] : null;
    }
}
