<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

/**
 * Checks GitHub Releases API for the latest version of a repository.
 *
 * Fetches releases via HttpClient and caches results via FileCache. A release is
 * checked again after the check interval, but stays readable for longer, so that
 * the plugin list can be rendered from the cache alone.
 */
class GitHubReleaseChecker
{
    private const ERROR_CACHE_TTL = 3600; // 1 hour for errors
    private const DISPLAY_TTL = 604800; // 1 week beyond the time a check is due
    private const USER_AGENT = 'osTicket-Plugin-UpdateChecker/';

    private FileCache $cache;
    private int $successTtl;
    private string $githubToken;
    private ?HttpClient $http;
    private string $version;

    public function __construct(
        FileCache $cache,
        int $successTtl = 21600,
        string $githubToken = '',
        ?HttpClient $http = null,
        string $version = 'dev'
    ) {
        $this->version = $version;
        $this->cache = $cache;
        $this->successTtl = $successTtl;
        $this->githubToken = $githubToken;
        // Without ext-curl there is no client, and every release counts as unknown
        $this->http = $http ?? (function_exists('curl_init') ? new CurlHttpClient() : null);
    }

    /**
     * The release known from an earlier check. Never sends a request.
     *
     * @return array{tag_name: string, html_url: string}|null
     */
    public function getCachedRelease(string $githubUrl): ?array
    {
        $parsed = $this->parseGitHubUrl($githubUrl);

        return $parsed === null ? null : $this->releaseFrom($this->cache->get($this->cacheKey($parsed)));
    }

    /**
     * Like getCachedRelease(), but asks GitHub first when a check is due.
     *
     * @return array{tag_name: string, html_url: string}|null
     */
    public function getLatestRelease(string $githubUrl): ?array
    {
        $parsed = $this->parseGitHubUrl($githubUrl);
        if ($parsed === null) {
            return null;
        }

        [$owner, $repo] = $parsed;
        $cacheKey = $this->cacheKey($parsed);
        $cached = $this->cache->get($cacheKey);

        if ($this->isFresh($cached)) {
            return $this->releaseFrom($cached);
        }

        $response = $this->fetchFromGitHub("https://api.github.com/repos/{$owner}/{$repo}/releases/latest");
        if ($response === false) {
            // No release (any more): that is an answer, so it is asked again after the check interval
            $this->cache->set($cacheKey, ['checked_at' => time(), 'failed' => false, 'none' => true], $this->successTtl);
            return null;
        }
        if ($response !== null && !is_string($response['html_url'] ?? null)) {
            $response['html_url'] = '';
        }
        $release = $this->releaseFrom($response);

        if ($release === null || $release['tag_name'] === '') {
            return $this->rememberFailure($cacheKey, $cached);
        }

        $this->cache->set(
            $cacheKey,
            $release + ['fetched_at' => time(), 'checked_at' => time(), 'failed' => false],
            $this->displayTtl()
        );

        return $release;
    }

    /** How long a release stays readable after it was confirmed. */
    private function displayTtl(): int
    {
        return $this->successTtl + self::DISPLAY_TTL;
    }

    /** @param array{0: string, 1: string} $parsed */
    private function cacheKey(array $parsed): string
    {
        return "github_release_{$parsed[0]}_{$parsed[1]}";
    }

    /** @return array{tag_name: string, html_url: string}|null */
    private function releaseFrom(mixed $entry): ?array
    {
        if (!is_array($entry) || !is_string($entry['tag_name'] ?? null)) {
            return null;
        }

        $url = $entry['html_url'] ?? null;
        // A response may lack a usable URL, the cache always holds one
        if (!is_string($url)) {
            return null;
        }

        return ['tag_name' => $entry['tag_name'], 'html_url' => $url];
    }

    private function isFresh(mixed $entry): bool
    {
        if (!is_array($entry) || !is_int($entry['checked_at'] ?? null)) {
            return false;
        }

        $failed = ($entry['failed'] ?? false) === true;
        if (!$failed && ($entry['none'] ?? false) !== true && $this->releaseFrom($entry) === null) {
            return false;
        }

        // A negative age means the clock ran ahead when the entry was written
        $age = time() - $entry['checked_at'];

        return $age >= 0 && $age < ($failed ? self::ERROR_CACHE_TTL : $this->successTtl);
    }

    /**
     * Keeps a release that was confirmed recently, so that a rate limit or an
     * outage does not remove the badge.
     *
     * @return array{tag_name: string, html_url: string}|null
     */
    private function rememberFailure(string $cacheKey, mixed $previous): ?array
    {
        $state = ['checked_at' => time(), 'failed' => true];
        $release = $this->releaseFrom($previous);

        if ($release !== null) {
            // Entries of version 1.0.1 have no fetch time
            $fetchedAt = is_array($previous) && is_int($previous['fetched_at'] ?? null)
                ? $previous['fetched_at']
                : time();
            $remaining = $fetchedAt + $this->displayTtl() - time();

            if ($remaining > 0) {
                $this->cache->set($cacheKey, $release + ['fetched_at' => $fetchedAt] + $state, $remaining);

                return $release;
            }
        }

        $this->cache->set($cacheKey, $state, self::ERROR_CACHE_TTL);

        return null;
    }

    /**
     * Check if a URL is a GitHub repository URL.
     */
    public function isGitHubUrl(string $url): bool
    {
        return $this->parseGitHubUrl($url) !== null;
    }

    /**
     * Parse a GitHub repository URL into [owner, repo].
     *
     * Only a plain repository URL is accepted: no subpath, query string or fragment.
     * Both parts end up in the API URL and the cache key, so the characters are restricted.
     *
     * @return array{0: string, 1: string}|null
     */
    public function parseGitHubUrl(string $url): ?array
    {
        $pattern = '#^(?:https?://)?(?:www\.)?github\.com/([a-z0-9-]+)/([a-z0-9._-]+)/?$#iD';
        if (!preg_match($pattern, trim($url), $matches)) {
            return null;
        }

        $owner = $matches[1];
        $repo = (string) preg_replace('/\.git$/i', '', $matches[2]);

        if (in_array($repo, ['', '.', '..'], true)) {
            return null;
        }

        return [$owner, $repo];
    }

    /**
     * Check if a newer version is available.
     */
    public function hasUpdate(string $currentVersion, string $latestVersion): bool
    {
        $current = ltrim($currentVersion, 'vV');
        $latest = ltrim($latestVersion, 'vV');

        if ($current === '' || $latest === '') {
            return false;
        }

        $segments = max($this->countSegments($current), $this->countSegments($latest));

        return version_compare(
            $this->padVersion($latest, $segments),
            $this->padVersion($current, $segments),
            '>'
        );
    }

    /** Number of dot-separated numbers at the start of a version. */
    private function countSegments(string $version): int
    {
        return preg_match('/^\d+(?:\.\d+)*/', $version, $matches) ? substr_count($matches[0], '.') + 1 : 0;
    }

    /** Append ".0" to the numbers, ahead of any pre-release suffix: 1.0-beta becomes 1.0.0-beta. */
    private function padVersion(string $version, int $segments): string
    {
        $count = $this->countSegments($version);
        if ($count === 0) {
            return $version;
        }

        return (string) preg_replace('/^\d+(?:\.\d+)*/', '$0' . str_repeat('.0', $segments - $count), $version);
    }

    /**
     * @return array<string, mixed>|false|null Decoded JSON response, false without a
     *                                         release (404), null on failure
     */
    private function fetchFromGitHub(string $apiUrl): array|false|null
    {
        if ($this->http === null) {
            return null;
        }

        $headers = [
            'Accept: application/vnd.github.v3+json',
            'User-Agent: ' . self::USER_AGENT . $this->version,
        ];

        if ($this->githubToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->githubToken;
        }

        $response = $this->http->get($apiUrl, $headers);
        $status = $response['status'] ?? 0;

        if ($status === 404) {
            return false;
        }

        if ($response === null || $status !== 200) {
            $path = parse_url($apiUrl, PHP_URL_PATH) ?: $apiUrl;
            error_log(sprintf('[UpdateCheck] GitHub API HTTP %d for %s', $status, $path));
            return null;
        }

        $data = json_decode($response['body'], true);
        return is_array($data) ? $data : null;
    }
}
