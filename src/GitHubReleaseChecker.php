<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck;

/**
 * Checks GitHub Releases API for the latest version of a repository.
 *
 * Fetches releases via HttpClient and caches results via FileCache.
 * Handles rate limits and errors gracefully.
 */
class GitHubReleaseChecker
{
    private const ERROR_CACHE_TTL = 3600; // 1 hour for errors
    private const USER_AGENT = 'osTicket-Plugin-UpdateChecker/0.1';

    private FileCache $cache;
    private int $successTtl;
    private string $githubToken;
    private ?HttpClient $http;

    public function __construct(
        FileCache $cache,
        int $successTtl = 21600,
        string $githubToken = '',
        ?HttpClient $http = null
    ) {
        $this->cache = $cache;
        $this->successTtl = $successTtl;
        $this->githubToken = $githubToken;
        // Without ext-curl there is no client, and every release counts as unknown
        $this->http = $http ?? (function_exists('curl_init') ? new CurlHttpClient() : null);
    }

    /**
     * Get the latest release info for a GitHub URL.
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
        $cacheKey = "github_release_{$owner}_{$repo}";

        // Check cache
        $cached = $this->cache->get($cacheKey);
        if ($cached === 'none') {
            return null;
        }
        if (is_array($cached) && is_string($cached['tag_name'] ?? null) && is_string($cached['html_url'] ?? null)) {
            return ['tag_name' => $cached['tag_name'], 'html_url' => $cached['html_url']];
        }

        // Fetch from GitHub API
        $apiUrl = "https://api.github.com/repos/{$owner}/{$repo}/releases/latest";
        $response = $this->fetchFromGitHub($apiUrl);

        if ($response === null) {
            $this->cache->set($cacheKey, 'none', self::ERROR_CACHE_TTL);
            return null;
        }

        $result = [
            'tag_name' => is_string($response['tag_name'] ?? null) ? $response['tag_name'] : '',
            'html_url' => is_string($response['html_url'] ?? null) ? $response['html_url'] : '',
        ];

        if (empty($result['tag_name'])) {
            $this->cache->set($cacheKey, 'none', self::ERROR_CACHE_TTL);
            return null;
        }

        $this->cache->set($cacheKey, $result, $this->successTtl);
        return $result;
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
     * @return array<string, mixed>|null Decoded JSON response or null on failure
     */
    private function fetchFromGitHub(string $apiUrl): ?array
    {
        if ($this->http === null) {
            return null;
        }

        $headers = [
            'Accept: application/vnd.github.v3+json',
            'User-Agent: ' . self::USER_AGENT,
        ];

        if ($this->githubToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->githubToken;
        }

        $response = $this->http->get($apiUrl, $headers);
        $status = $response['status'] ?? 0;

        if ($response === null || $status !== 200) {
            $path = parse_url($apiUrl, PHP_URL_PATH) ?: $apiUrl;
            error_log(sprintf('[UpdateCheck] GitHub API HTTP %d for %s', $status, $path));
            return null;
        }

        $data = json_decode($response['body'], true);
        return is_array($data) ? $data : null;
    }
}
