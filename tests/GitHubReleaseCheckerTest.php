<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use Mmd\UpdateCheck\CurlHttpClient;
use Mmd\UpdateCheck\FileCache;
use Mmd\UpdateCheck\GitHubReleaseChecker;
use Mmd\UpdateCheck\Tests\Stubs\FakeHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubReleaseChecker::class)]
#[UsesClass(CurlHttpClient::class)]
#[UsesClass(FileCache::class)]
class GitHubReleaseCheckerTest extends TestCase
{
    private const URL = 'https://github.com/user/repo';
    private const API_URL = 'https://api.github.com/repos/user/repo/releases/latest';
    private const CACHE_KEY = 'github_release_user_repo';
    private const RELEASE = [
        'tag_name' => 'v2.0.0',
        'html_url' => 'https://github.com/user/repo/releases/tag/v2.0.0',
    ];
    private const TOKEN = 'secret-token';

    private GitHubReleaseChecker $checker;
    private FileCache $cache;
    private string $dir;
    private string $logFile;
    private string $previousLog;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/osticket-update-check-test-' . bin2hex(random_bytes(6));
        $this->cache = new FileCache($this->dir);
        $this->checker = new GitHubReleaseChecker($this->cache);

        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'update-check-log-');
        $this->previousLog = (string) ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog);
        unlink($this->logFile);

        $this->cache->clear();
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    // =========================================================================
    // parseGitHubUrl()
    // =========================================================================

    public function testParseGitHubUrlWithHttps(): void
    {
        $result = $this->checker->parseGitHubUrl('https://github.com/markus-michalski/osticket-api-endpoints');
        $this->assertSame(['markus-michalski', 'osticket-api-endpoints'], $result);
    }

    public function testParseGitHubUrlWithHttp(): void
    {
        $result = $this->checker->parseGitHubUrl('http://github.com/user/repo');
        $this->assertSame(['user', 'repo'], $result);
    }

    public function testParseGitHubUrlWithGitSuffix(): void
    {
        $result = $this->checker->parseGitHubUrl('https://github.com/user/repo.git');
        $this->assertSame(['user', 'repo'], $result);
    }

    public function testParseGitHubUrlWithTrailingSlash(): void
    {
        $result = $this->checker->parseGitHubUrl('https://github.com/user/repo/');
        $this->assertSame(['user', 'repo'], $result);
    }

    public function testParseGitHubUrlWithoutProtocol(): void
    {
        $result = $this->checker->parseGitHubUrl('github.com/user/repo');
        $this->assertSame(['user', 'repo'], $result);
    }

    public function testParseGitHubUrlReturnsNullForNonGithub(): void
    {
        $this->assertNull($this->checker->parseGitHubUrl('https://gitlab.com/user/repo'));
    }

    public function testParseGitHubUrlReturnsNullForEmpty(): void
    {
        $this->assertNull($this->checker->parseGitHubUrl(''));
    }

    public function testParseGitHubUrlReturnsNullForMalformed(): void
    {
        $this->assertNull($this->checker->parseGitHubUrl('https://github.com/'));
        $this->assertNull($this->checker->parseGitHubUrl('https://github.com/only-owner'));
    }

    public function testParseGitHubUrlWithSubpath(): void
    {
        // URLs with extra path segments should NOT match
        $this->assertNull($this->checker->parseGitHubUrl('https://github.com/user/repo/tree/main'));
    }

    // =========================================================================
    // isGitHubUrl()
    // =========================================================================

    public function testIsGitHubUrlReturnsTrue(): void
    {
        $this->assertTrue($this->checker->isGitHubUrl('https://github.com/user/repo'));
    }

    public function testIsGitHubUrlReturnsFalse(): void
    {
        $this->assertFalse($this->checker->isGitHubUrl('https://example.com'));
        $this->assertFalse($this->checker->isGitHubUrl(''));
    }

    // =========================================================================
    // hasUpdate()
    // =========================================================================

    public function testHasUpdateReturnsTrueWhenNewer(): void
    {
        $this->assertTrue($this->checker->hasUpdate('1.0.0', '1.2.0'));
    }

    public function testHasUpdateReturnsTrueWithVPrefix(): void
    {
        $this->assertTrue($this->checker->hasUpdate('v1.0.0', 'v1.2.0'));
    }

    public function testHasUpdateReturnsTrueWithMixedPrefix(): void
    {
        $this->assertTrue($this->checker->hasUpdate('1.0.0', 'v1.2.0'));
        $this->assertTrue($this->checker->hasUpdate('v1.0.0', '1.2.0'));
    }

    public function testHasUpdateReturnsFalseWhenSame(): void
    {
        $this->assertFalse($this->checker->hasUpdate('1.0.0', '1.0.0'));
        $this->assertFalse($this->checker->hasUpdate('v1.0.0', '1.0.0'));
    }

    public function testHasUpdateReturnsFalseWhenOlder(): void
    {
        $this->assertFalse($this->checker->hasUpdate('2.0.0', '1.0.0'));
    }

    public function testHasUpdateReturnsFalseForEmptyStrings(): void
    {
        $this->assertFalse($this->checker->hasUpdate('', '1.0.0'));
        $this->assertFalse($this->checker->hasUpdate('1.0.0', ''));
        $this->assertFalse($this->checker->hasUpdate('', ''));
    }

    public function testHasUpdateHandlesPatchVersions(): void
    {
        $this->assertTrue($this->checker->hasUpdate('1.0.0', '1.0.1'));
        $this->assertFalse($this->checker->hasUpdate('1.0.1', '1.0.0'));
    }

    public function testHasUpdateHandlesPreRelease(): void
    {
        // version_compare treats 1.0.0-beta < 1.0.0
        $this->assertTrue($this->checker->hasUpdate('1.0.0-beta', '1.0.0'));
    }

    // =========================================================================
    // getLatestRelease()
    // =========================================================================

    #[Test]
    public function returnsAndCachesTheLatestRelease(): void
    {
        $http = $this->respond(200, self::RELEASE + ['draft' => false]);
        $checker = new GitHubReleaseChecker($this->cache, 7200, '', $http);

        $this->assertSame(self::RELEASE, $checker->getLatestRelease(self::URL));
        $this->assertSame(self::RELEASE, $checker->getLatestRelease(self::URL));

        $this->assertSame([self::API_URL], array_column($http->requests, 'url'));
        $this->assertCacheTtl(7200);
        $this->assertSame('', $this->log());
    }

    #[Test]
    #[DataProvider('failedRequests')]
    public function logsAndCachesAFailedRequest(?array $response, int $loggedStatus): void
    {
        $http = new FakeHttpClient($response);
        $checker = new GitHubReleaseChecker($this->cache, 7200, self::TOKEN, $http);

        $this->assertNull($checker->getLatestRelease(self::URL));
        $this->assertNull($checker->getLatestRelease(self::URL));

        $this->assertCount(1, $http->requests);
        $this->assertSame('none', $this->cache->get(self::CACHE_KEY));
        $this->assertCacheTtl(3600);
        $this->assertStringEndsWith(
            "[UpdateCheck] GitHub API HTTP {$loggedStatus} for /repos/user/repo/releases/latest\n",
            $this->log()
        );
        $this->assertStringNotContainsString('api.github.com', $this->log());
        $this->assertStringNotContainsString(self::TOKEN, $this->log());
    }

    /** @return iterable<string, array{array{status: int, body: string}|null, int}> */
    public static function failedRequests(): iterable
    {
        $body = (string) json_encode(self::RELEASE);

        yield 'not found' => [['status' => 404, 'body' => $body], 404];
        yield 'not modified' => [['status' => 304, 'body' => $body], 304];
        yield 'rate limit' => [['status' => 403, 'body' => $body], 403];
        yield 'transport failure' => [null, 0];
    }

    #[Test]
    #[DataProvider('unusableBodies')]
    public function cachesAnUnusableBodyAsNone(string $body): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => $body]);
        $checker = new GitHubReleaseChecker($this->cache, 7200, '', $http);

        $this->assertNull($checker->getLatestRelease(self::URL));

        $this->assertCount(1, $http->requests);
        $this->assertSame('none', $this->cache->get(self::CACHE_KEY));
        $this->assertCacheTtl(3600);
        $this->assertSame('', $this->log());
    }

    /** @return iterable<string, array{string}> */
    public static function unusableBodies(): iterable
    {
        yield 'invalid JSON' => ['<html>'];
        yield 'JSON scalar' => ['"v2.0.0"'];
        yield 'missing tag_name' => ['{"html_url":"https://github.com/user/repo"}'];
        yield 'empty tag_name' => ['{"tag_name":"","html_url":"https://github.com/user/repo"}'];
        yield 'non-string tag_name' => ['{"tag_name":2,"html_url":"https://github.com/user/repo"}'];
    }

    #[Test]
    #[DataProvider('bodiesWithoutUsableHtmlUrl')]
    public function returnsAnEmptyUrlWithoutUsableHtmlUrl(string $body): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => $body]);
        $checker = new GitHubReleaseChecker($this->cache, 7200, '', $http);

        $this->assertSame(['tag_name' => 'v2.0.0', 'html_url' => ''], $checker->getLatestRelease(self::URL));
    }

    /** @return iterable<string, array{string}> */
    public static function bodiesWithoutUsableHtmlUrl(): iterable
    {
        yield 'missing html_url' => ['{"tag_name":"v2.0.0"}'];
        yield 'non-string html_url' => ['{"tag_name":"v2.0.0","html_url":["x"]}'];
    }

    #[Test]
    public function sendsTheTokenAsAuthorizationHeader(): void
    {
        $http = $this->respond(200, self::RELEASE);
        (new GitHubReleaseChecker($this->cache, 7200, self::TOKEN, $http))->getLatestRelease(self::URL);

        $this->assertContains('Authorization: Bearer ' . self::TOKEN, $http->requests[0]['headers']);
    }

    #[Test]
    public function sendsNoAuthorizationHeaderWithoutToken(): void
    {
        $http = $this->respond(200, self::RELEASE);
        (new GitHubReleaseChecker($this->cache, 7200, '', $http))->getLatestRelease(self::URL);

        $this->assertSame([
            'Accept: application/vnd.github.v3+json',
            'User-Agent: osTicket-Plugin-UpdateChecker/0.1',
        ], $http->requests[0]['headers']);
    }

    #[Test]
    public function sendsNoRequestForANonGitHubUrl(): void
    {
        $http = $this->respond(200, self::RELEASE);
        $checker = new GitHubReleaseChecker($this->cache, 7200, '', $http);

        $this->assertNull($checker->getLatestRelease('https://gitlab.com/user/repo'));
        $this->assertSame([], $http->requests);
    }

    #[Test]
    #[DataProvider('unexpectedCacheEntries')]
    public function ignoresCachedEntryWithUnexpectedShape(mixed $entry): void
    {
        $this->cache->set(self::CACHE_KEY, $entry, 3600);
        $http = $this->respond(200, self::RELEASE);
        $checker = new GitHubReleaseChecker($this->cache, 7200, '', $http);

        $this->assertSame(self::RELEASE, $checker->getLatestRelease(self::URL));
        $this->assertCount(1, $http->requests);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unexpectedCacheEntries(): iterable
    {
        yield 'string' => ['garbage'];
        yield 'empty array' => [[]];
        yield 'missing html_url' => [['tag_name' => 'v2.0.0']];
        yield 'non-string tag_name' => [['tag_name' => 2, 'html_url' => 'x']];
    }

    /** The unreachable proxy keeps the request local. */
    #[Test]
    public function usesCurlWithoutAnInjectedClient(): void
    {
        $previous = getenv('https_proxy');
        putenv('https_proxy=http://127.0.0.1:1');

        try {
            $this->assertNull((new GitHubReleaseChecker($this->cache))->getLatestRelease(self::URL));
        } finally {
            putenv($previous === false ? 'https_proxy' : 'https_proxy=' . $previous);
        }

        $this->assertStringContainsString('GitHub API HTTP 0', $this->log());
    }

    /** Runs in its own PHP process, because functions can only be disabled at startup. */
    #[Test]
    public function returnsNullWithoutLoggingWhenCurlIsMissing(): void
    {
        $code = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . ' $cache = new Mmd\UpdateCheck\FileCache(' . var_export($this->dir, true) . ');'
            . ' $checker = new Mmd\UpdateCheck\GitHubReleaseChecker($cache);'
            . ' var_dump($checker->getLatestRelease(' . var_export(self::URL, true) . '));';

        exec(sprintf(
            '%s -d disable_functions=curl_init -d display_errors=0 -d log_errors=1 -d error_log=%s -r %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->logFile),
            escapeshellarg($code)
        ), $output, $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['NULL'], $output);
        $this->assertSame('none', $this->cache->get(self::CACHE_KEY));
        $this->assertSame('', $this->log());
    }

    /** @param array<string, mixed> $body */
    private function respond(int $status, array $body): FakeHttpClient
    {
        return new FakeHttpClient(['status' => $status, 'body' => (string) json_encode($body)]);
    }

    private function assertCacheTtl(int $expected): void
    {
        $entry = json_decode((string) file_get_contents($this->dir . '/' . self::CACHE_KEY . '.json'), true);

        $this->assertEqualsWithDelta(time() + $expected, $entry['expires_at'], 5);
    }

    private function log(): string
    {
        return (string) file_get_contents($this->logFile);
    }
}
