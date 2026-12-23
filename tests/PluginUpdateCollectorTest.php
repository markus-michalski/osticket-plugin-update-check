<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use Mmd\UpdateCheck\FileCache;
use Mmd\UpdateCheck\GitHubReleaseChecker;
use Mmd\UpdateCheck\PluginUpdateCollector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/OsTicketStubs.php';

#[CoversClass(PluginUpdateCollector::class)]
#[UsesClass(GitHubReleaseChecker::class)]
#[UsesClass(FileCache::class)]
class PluginUpdateCollectorTest extends TestCase
{
    private const URL = 'https://github.com/owner/repo';
    private const RELEASE_URL = 'https://github.com/owner/repo/releases/tag/v2.0.0';
    private const RELEASE = ['tag_name' => 'v2.0.0', 'html_url' => self::RELEASE_URL];

    private string $logFile;
    private string $previousLog;

    protected function setUp(): void
    {
        if (!defined('INCLUDE_DIR')) {
            define('INCLUDE_DIR', '/osticket/include/');
        }

        \PluginManager::$installed = [];
        \PluginManager::$info = [];

        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'update-check-log-');
        $this->previousLog = (string) ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog);
        unlink($this->logFile);
    }

    #[Test]
    public function reportsAvailableUpdate(): void
    {
        $this->install(1, 'good', '1.0.0', ['url' => self::URL]);

        $this->assertSame([1 => $this->update('1.0.0')], $this->collect());
        $this->assertSame('', $this->log());
    }

    #[Test]
    #[DataProvider('invalidUrls')]
    public function skipsPluginWithInvalidUrl(mixed $url): void
    {
        $this->install(1, 'bad', '1.0.0', ['url' => $url]);
        $this->install(2, 'good', '1.0.0', ['url' => self::URL]);

        $this->assertSame([2 => $this->update('1.0.0')], $this->collect());
        $this->assertSame('', $this->log());
    }

    /** @return array<string, array{mixed}> */
    public static function invalidUrls(): array
    {
        return [
            'array' => [[self::URL]],
            'int' => [42],
            'null' => [null],
            'empty string' => [''],
        ];
    }

    #[Test]
    #[DataProvider('numericVersions')]
    public function acceptsNumericVersion(int|float $version, string $expected): void
    {
        $this->install(1, 'numeric', $version, ['url' => self::URL]);

        $this->assertSame([1 => $this->update($expected)], $this->collect());
        $this->assertSame('', $this->log());
    }

    /** @return array<string, array{int|float, string}> */
    public static function numericVersions(): array
    {
        return [
            'int' => [1, '1'],
            'float' => [1.5, '1.5'],
        ];
    }

    #[Test]
    public function skipsPluginWithNonScalarVersion(): void
    {
        $this->install(1, 'bad', ['1.0.0'], ['url' => self::URL]);
        $this->install(2, 'good', '1.0.0', ['url' => self::URL]);

        $this->assertSame([2 => $this->update('1.0.0')], $this->collect());
        $this->assertSame('', $this->log());
    }

    #[Test]
    public function logsFailingPluginAndCollectsTheOthers(): void
    {
        $this->install(1, 'first', '1.0.0', ['url' => self::URL]);
        $this->install(2, 'broken', '1.0.0', new \ParseError('syntax error'));
        $this->install(3, 'last', '1.1.0', ['url' => self::URL]);

        $this->assertSame(
            [1 => $this->update('1.0.0'), 3 => $this->update('1.1.0')],
            $this->collect()
        );
        $this->assertStringContainsString('[UpdateCheck]', $this->log());
        $this->assertStringContainsString('plugins/broken', $this->log());
        $this->assertStringContainsString('syntax error', $this->log());
    }

    #[Test]
    public function skipsEntryThatIsNoPlugin(): void
    {
        \PluginManager::$installed['plugins/bad'] = new \stdClass();
        $this->install(2, 'good', '1.0.0', ['url' => self::URL]);

        $this->assertSame([2 => $this->update('1.0.0')], $this->collect());
        $this->assertSame('', $this->log());
    }

    #[Test]
    public function skipsPluginWithoutMetadata(): void
    {
        $this->install(1, 'bad', '1.0.0', false);
        $this->install(2, 'good', '1.0.0', ['url' => self::URL]);

        $this->assertSame([2 => $this->update('1.0.0')], $this->collect());
        $this->assertSame('', $this->log());
    }

    #[Test]
    public function skipsPluginWithoutRelease(): void
    {
        $this->install(1, 'unreleased', '1.0.0', ['url' => self::URL]);

        $this->assertSame([], $this->collect(null));
        $this->assertSame('', $this->log());
    }

    #[Test]
    public function skipsPluginThatIsUpToDate(): void
    {
        $this->install(1, 'current', '2.0.0', ['url' => self::URL]);
        $this->install(2, 'newer', '2.1.0', ['url' => self::URL]);

        $this->assertSame([], $this->collect());
        $this->assertSame('', $this->log());
    }

    #[Test]
    public function reportsTheLatestVersionWithoutUpperCasePrefix(): void
    {
        $this->install(1, 'good', '1.0.0', ['url' => self::URL]);

        $this->assertSame(
            [1 => $this->update('1.0.0')],
            $this->collect(['tag_name' => 'V2.0.0', 'html_url' => self::RELEASE_URL])
        );
    }

    private function install(int $id, string $name, mixed $version, mixed $info): void
    {
        $path = 'plugins/' . $name;
        \PluginManager::$installed[$path] = new \Plugin($id, $path, $version);
        \PluginManager::$info[INCLUDE_DIR . $path] = $info;
    }

    /**
     * @param array{tag_name: string, html_url: string}|null $release
     * @return array<int, array{current: string, latest: string, url: string}>
     */
    private function collect(?array $release = self::RELEASE): array
    {
        $real = new GitHubReleaseChecker(new FileCache(sys_get_temp_dir()));

        $checker = $this->createMock(GitHubReleaseChecker::class);
        $checker->method('isGitHubUrl')->willReturnCallback($real->isGitHubUrl(...));
        $checker->method('hasUpdate')->willReturnCallback($real->hasUpdate(...));
        $checker->method('getLatestRelease')->willReturn($release);

        return (new PluginUpdateCollector($checker))->collectUpdates();
    }

    /** @return array{current: string, latest: string, url: string} */
    private function update(string $current): array
    {
        return ['current' => $current, 'latest' => '2.0.0', 'url' => self::RELEASE_URL];
    }

    private function log(): string
    {
        return (string) file_get_contents($this->logFile);
    }
}
