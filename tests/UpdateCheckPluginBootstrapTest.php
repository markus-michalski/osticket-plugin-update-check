<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs bootstrap() in its own PHP process: it needs osTicket globals, and the
 * test process always has the Composer autoloader registered.
 */
#[CoversNothing]
class UpdateCheckPluginBootstrapTest extends TestCase
{
    private const FRAGMENT = '<div id="content"></div>';
    private const DOCUMENT = '<html><head></head><body></body></html>';
    private const PJAX = ['HTTP_X_PJAX' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
    private const AJAX = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/update-check-bootstrap-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/tmp', 0700);
        copy(dirname(__DIR__) . '/class.UpdateCheckPlugin.php', $this->dir . '/class.UpdateCheckPlugin.php');
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    #[Test]
    public function pageStillRendersWithoutAutoloader(): void
    {
        [$output, $log] = $this->bootstrapWithoutAutoloader('/scp/plugins.php');

        $this->assertSame(['page rendered, buffers: 0'], $output);
        $this->assertStringContainsString('[UpdateCheck] Bootstrap failed', $log);
    }

    #[Test]
    #[DataProvider('otherScripts')]
    public function otherPagesLogNothingWithoutAutoloader(string $script): void
    {
        [$output, $log] = $this->bootstrapWithoutAutoloader($script);

        $this->assertSame(['page rendered, buffers: 0'], $output);
        $this->assertSame('', $log);
    }

    /** @return iterable<string, array{string}> */
    public static function otherScripts(): iterable
    {
        yield 'other page' => ['/scp/tickets.php'];
        yield 'similar name' => ['/scp/myplugins.php'];
        yield 'no script name' => [''];
    }

    /** The Composer autoloader throws on a PHP version below the one in composer.json. */
    #[Test]
    #[DataProvider('unsupportedPhpLogs')]
    public function skipsTheAutoloaderOnAnUnsupportedPhpVersion(string $script, string $expectedLog): void
    {
        $file = $this->dir . '/class.UpdateCheckPlugin.php';
        file_put_contents($file, str_replace('80200', '990000', (string) file_get_contents($file)));
        mkdir($this->dir . '/vendor');
        file_put_contents($this->dir . '/vendor/autoload.php', '<?php throw new RuntimeException("platform check");');

        [$output, $log] = $this->bootstrapWithoutAutoloader($script);

        $this->assertSame(['page rendered, buffers: 0'], $output);
        $this->assertSame($expectedLog, (string) preg_replace('/^\[[^]]+\] /', '', $log));
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsupportedPhpLogs(): iterable
    {
        yield 'plugin list' => [
            '/scp/plugins.php',
            '[UpdateCheck] PHP 8.2 or later is required, no update badges are shown. Running: ' . PHP_VERSION . "\n",
        ];
        yield 'other page' => ['/scp/tickets.php', ''];
    }

    private const CRON = '$data = []; Signal::send("cron", null, $data);';

    #[Test]
    public function refreshesTheReleasesOnCronWithTheConfiguration(): void
    {
        mkdir($this->cacheDir(), 0700);
        // osTicket drops the side loaded config after bootstrap(), before cron runs
        $setup = $this->fakeClient()
            . ' Plugin::$config = new PluginConfig("plugin.1.instance.1",'
            . ' ["cache_ttl" => "3", "github_token" => " secret-token "]);';

        [, $log] = $this->runBootstrap($setup, '/scp/autocron.php', [], 'Plugin::$config = null; ' . self::CRON);

        $this->assertSame('', $log);
        $this->assertStringEndsWith(
            "\nAuthorization: Bearer secret-token",
            (string) file_get_contents($this->dir . '/headers.txt')
        );
        $entry = json_decode((string) file_get_contents($this->cacheDir() . '/github_release_owner_repo.json'), true);
        $this->assertSame('v2.0.0', $entry['data']['tag_name']);
        $this->assertEqualsWithDelta(time(), $entry['data']['checked_at'], 30);
    }

    /** plugin.php is the only place that states the version. */
    #[Test]
    public function identifiesItselfWithTheVersionFromThePluginMetadata(): void
    {
        mkdir($this->cacheDir(), 0700);
        file_put_contents($this->dir . '/plugin.php', '<?php return ["version" => "9.8.7"];');

        $this->runBootstrap($this->fakeClient(), '/scp/autocron.php', [], self::CRON);

        $this->assertStringContainsString(
            "User-Agent: osTicket-Plugin-UpdateChecker/9.8.7",
            (string) file_get_contents($this->dir . '/headers.txt')
        );
    }

    /** A CLI cron may run as another user, whose directory the web server could not use. */
    #[Test]
    public function cliCronNeverCreatesTheCacheDirectory(): void
    {
        [, $log] = $this->runBootstrap($this->fakeClient(), '/api/cron.php', [], self::CRON);

        $this->assertSame('', $log);
        $this->assertDirectoryDoesNotExist($this->cacheDir());
        $this->assertFileDoesNotExist($this->dir . '/headers.txt');
    }

    /** Cron runs every few minutes, so a missing vendor/ must not be logged each time. */
    #[Test]
    public function cronStaysSilentWithoutAutoloader(): void
    {
        [$output, $log] = $this->runBootstrap('', '/api/cron.php', [], self::CRON . ' echo "done";');

        $this->assertSame(['done'], $output);
        $this->assertSame('', $log);
    }

    #[Test]
    public function thePluginListSendsNoRequest(): void
    {
        [$output, $log] = $this->runBootstrap(
            $this->fakeClient(),
            '/scp/plugins.php',
            [],
            'echo ' . var_export(self::DOCUMENT, true) . ';'
        );

        $this->assertSame([self::DOCUMENT], $output);
        $this->assertSame('', $log);
        $this->assertFileDoesNotExist($this->dir . '/headers.txt');
    }

    #[Test]
    public function thePluginListLogsAnUnusableCache(): void
    {
        file_put_contents($this->cacheDir(), 'not a directory');
        $autoloader = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';';

        [, $log] = $this->runBootstrap(
            $autoloader,
            '/scp/plugins.php',
            [],
            'echo ' . var_export(self::DOCUMENT, true) . ';'
        );

        $this->assertStringContainsString('[UpdateCheck] Cache directory is unusable, no update badges are shown', $log);
    }

    /** @param list<array<string, mixed>> $added */
    #[Test]
    #[DataProvider('singletonSetups')]
    public function enableCreatesTheSingletonInstanceOnlyOnce(string $setup, array $added, string $expectedLog): void
    {
        [$output, $log] = $this->runBootstrap(
            $setup,
            '/scp/tickets.php',
            [],
            'echo json_encode([(new UpdateCheckPlugin())->enable(), Plugin::$addedInstances]);'
        );

        $this->assertSame([true, $added], json_decode(implode("\n", $output), true));
        $this->assertSame($expectedLog, (string) preg_replace('/^\[[^]]+\] /', '', $log));
    }

    /** @return iterable<string, array{string, list<array<string, mixed>>, string}> */
    public static function singletonSetups(): iterable
    {
        $vars = ['name' => '', 'isactive' => 1, 'notes' => 'Auto-created singleton instance'];

        yield 'no instance yet' => ['', [$vars], ''];
        yield 'instance exists' => ['Plugin::$instances = [new PluginInstance()];', [], ''];
        yield 'creation fails' => [
            'Plugin::$addInstanceError = "not saved";',
            [$vars],
            "[UpdateCheck] Creating the plugin instance failed: not saved\n",
        ];
        yield 'creation fails silently' => [
            'Plugin::$addInstanceFails = true;',
            [$vars],
            "[UpdateCheck] Creating the plugin instance failed: unknown reason\n",
        ];
        yield 'instance stays disabled' => [
            'Plugin::$instanceUpdateError = "not enabled";',
            [$vars],
            "[UpdateCheck] Creating the plugin instance failed: not enabled\n",
        ];
    }

    /** osTicket offers "Add New Instance" unless the plugin says it is not multi-instance. */
    #[Test]
    public function allowsOnlyOneInstance(): void
    {
        [$output] = $this->runBootstrap(
            '',
            '/scp/tickets.php',
            [],
            'var_export((new UpdateCheckPlugin())->isMultiInstance());'
        );

        $this->assertSame(['false'], $output);
    }

    /** Installations may still hold a second instance, which osTicket bootstraps as well. */
    #[Test]
    public function registersTheInjectionOnlyOnce(): void
    {
        $this->cacheRelease();
        $autoloader = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';';

        [$output, $log] = $this->runBootstrap(
            $autoloader,
            '/scp/plugins.php',
            [],
            '(new UpdateCheckPlugin())->bootstrap(); echo "buffers: ", ob_get_level() - $level;'
        );

        $this->assertSame(['buffers: 1'], $output);
        $this->assertSame('', $log);
    }

    #[Test]
    public function leavesNoBufferBehindWhenAServiceIsMissing(): void
    {
        $src = var_export(dirname(__DIR__) . '/src/', true);
        $autoloader = 'spl_autoload_register(function (string $class): void {'
            . ' $name = substr($class, strlen("Mmd\\\\UpdateCheck\\\\"));'
            . ' if (str_starts_with($class, "Mmd\\\\") && $name !== "PluginListInjection") {'
            . ' require ' . $src . ' . $name . ".php"; } });';

        [$output, $log] = $this->runBootstrap($autoloader, '/scp/plugins.php', [], 'echo "page rendered, buffers: ",'
            . ' ob_get_level() - $level;');

        $this->assertSame(['page rendered, buffers: 0'], $output);
        $this->assertStringContainsString('PluginListInjection', $log);
    }

    #[Test]
    public function logsAnUnreadableConfiguration(): void
    {
        $this->cacheRelease();
        $autoloader = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . ' Plugin::$configError = "config broken";';

        // osTicket drops the instance config after bootstrap(), so only bootstrap() can see the error
        [$output, $log] = $this->runBootstrap(
            $autoloader,
            '/scp/plugins.php',
            [],
            'Plugin::$configError = null; echo ' . var_export(self::DOCUMENT, true) . ';'
        );

        $this->assertStringContainsString('[UpdateCheck] Reading the configuration failed', $log);
        $this->assertSame(1, substr_count($log, 'config broken'));
        $this->assertStringContainsString('window.__pluginUpdates', implode("\n", $output));
    }

    #[Test]
    public function otherPagesDoNotLogAnUnreadableConfiguration(): void
    {
        $autoloader = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . ' Plugin::$configError = "config broken";';

        [, $log] = $this->runBootstrap($autoloader, '/scp/tickets.php', [], 'echo "done";');

        $this->assertSame('', $log);
    }

    /** @param array<string, string> $server */
    #[Test]
    #[DataProvider('requests')]
    public function addsBadgeDataToTheResponse(array $server, string $page, bool $injected): void
    {
        $this->cacheRelease();
        $autoloader = 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';';

        [$output, $log] = $this->runBootstrap(
            $autoloader,
            '/scp/plugins.php',
            $server,
            'echo ' . var_export($page, true) . ';'
        );
        $html = implode("\n", $output);

        $this->assertSame('', $log);
        if ($injected) {
            $this->assertStringContainsString('window.__pluginUpdates={"7"', $html);
        } else {
            $this->assertSame($page, $html);
        }
    }

    /** @return iterable<string, array{array<string, string>, string, bool}> */
    public static function requests(): iterable
    {
        yield 'full page load' => [[], self::DOCUMENT, true];
        yield 'PJAX navigation' => [self::PJAX, self::FRAGMENT, true];
        yield 'plain AJAX' => [self::AJAX, self::DOCUMENT, false];
        yield 'subdirectory install' => [['SCRIPT_NAME' => '/support/scp/plugins.php'], self::DOCUMENT, true];
    }

    /** @return array{list<string>, string} */
    private function bootstrapWithoutAutoloader(string $script): array
    {
        return $this->runBootstrap('', $script, [], 'echo "page rendered, buffers: ", ob_get_level() - $level;');
    }

    #[Test]
    #[DataProvider('cacheDurations')]
    public function cronAppliesTheCacheDuration(string $duration, int $age, bool $asks): void
    {
        $this->cacheRelease(['checked_at' => time() - $age, 'failed' => false]);
        $setup = $this->fakeClient()
            . ' Plugin::$config = new PluginConfig("plugin.1.instance.1",'
            . ' ["cache_ttl" => ' . var_export($duration, true) . ']);';

        [, $log] = $this->runBootstrap($setup, '/scp/autocron.php', [], self::CRON);

        $this->assertSame('', $log);
        $this->assertSame($asks, is_file($this->dir . '/headers.txt'));
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function cacheDurations(): iterable
    {
        yield 'not yet due' => ['3', 2 * 3600, false];
        yield 'due' => ['3', 4 * 3600, true];
        yield 'below the minimum of one hour' => ['-1', 600, false];
    }

    #[Test]
    public function cronNeverThrows(): void
    {
        mkdir($this->cacheDir(), 0700);
        $setup = $this->fakeClient() . ' PluginManager::$failure = "plugin table gone";';

        [$output, $log] = $this->runBootstrap($setup, '/scp/autocron.php', [], self::CRON . ' echo "done";');

        $this->assertSame(['done'], $output);
        $this->assertStringContainsString('[UpdateCheck] Refreshing the release data failed: plugin table gone', $log);
    }

    #[Test]
    public function cronSkipsWhileAnotherRunHoldsTheLock(): void
    {
        mkdir($this->cacheDir(), 0700);
        $lock = fopen($this->cacheDir() . '/refresh.lock', 'c');
        $this->assertNotFalse($lock);
        $this->assertTrue(flock($lock, LOCK_EX));

        [, $log] = $this->runBootstrap($this->fakeClient(), '/scp/autocron.php', [], self::CRON);
        fclose($lock);

        $this->assertSame('', $log);
        $this->assertFileDoesNotExist($this->dir . '/headers.txt');
    }

    /** The overall time limit of one cron run. */
    #[Test]
    public function cronHasTwentySecondsForItsRequests(): void
    {
        [$output] = $this->runBootstrap(
            '',
            '/scp/tickets.php',
            [],
            'echo (new ReflectionClassConstant("UpdateCheckPlugin", "REFRESH_BUDGET"))->getValue();'
        );

        $this->assertSame(['20'], $output);
    }

    /** With less time than one request may take, cron must not start any. */
    #[Test]
    public function cronKeepsToItsTimeLimit(): void
    {
        mkdir($this->cacheDir(), 0700);
        $file = $this->dir . '/class.UpdateCheckPlugin.php';
        $source = str_replace('REFRESH_BUDGET = 20;', 'REFRESH_BUDGET = 4;', (string) file_get_contents($file), $count);
        $this->assertSame(1, $count);
        file_put_contents($file, $source);

        [, $log] = $this->runBootstrap($this->fakeClient(), '/scp/autocron.php', [], self::CRON);

        $this->assertSame('', $log);
        $this->assertFileDoesNotExist($this->dir . '/headers.txt');
    }

    /** A crontab may run api/cron.php with php-cgi, which is a command line run too. */
    #[Test]
    public function phpCgiCronNeverCreatesTheCacheDirectory(): void
    {
        $binaries = array_filter(
            [
                dirname(PHP_BINARY) . '/php-cgi' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
                dirname(PHP_BINARY) . '/php-cgi',
            ],
            is_executable(...)
        );
        if ($binaries === []) {
            $this->markTestSkipped('php-cgi is not installed');
        }
        $this->writeScript($this->fakeClient(), '/api/cron.php', [], self::CRON . ' echo PHP_SAPI;');

        exec(sprintf(
            'env -u REQUEST_METHOD -u HTTP_HOST %s -q -d sys_temp_dir=%s -f %s',
            escapeshellarg((string) reset($binaries)),
            escapeshellarg($this->dir . '/tmp'),
            escapeshellarg($this->dir . '/run.php')
        ), $output, $exitCode);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['cgi-fcgi'], $output);
        $this->assertDirectoryDoesNotExist($this->cacheDir());
    }

    /** The staff auto-cron runs inside the web server, which may create the directory. */
    #[Test]
    public function webCronCreatesTheCacheDirectory(): void
    {
        $this->writeScript($this->fakeClient(), '/scp/autocron.php', [], self::CRON);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $null = ['file', '/dev/null', 'w'];
        $server = proc_open(
            [PHP_BINARY, '-d', 'sys_temp_dir=' . $this->dir . '/tmp', '-S', $address, $this->dir . '/run.php'],
            [['file', '/dev/null', 'r'], $null, $null],
            $pipes
        );
        $this->assertNotFalse($server);

        try {
            $deadline = microtime(true) + 5;
            do {
                $response = @file_get_contents('http://' . $address . '/');
                usleep(20000);
            } while ($response === false && microtime(true) < $deadline);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $this->assertFileExists($this->cacheDir() . '/github_release_owner_repo.json');
        $this->assertSame(0700, fileperms($this->cacheDir()) & 0777);
    }

    /** Replaces the default client, so that no request goes to GitHub. */
    private function fakeClient(): string
    {
        file_put_contents($this->dir . '/client.php', '<?php namespace Mmd\UpdateCheck;'
            . ' class CurlHttpClient implements HttpClient { public const TIMEOUT = 5;'
            . ' public function get(string $url, array $headers): ?array {'
            . ' file_put_contents(__DIR__ . "/headers.txt", implode("\n", $headers));'
            . ' return ["status" => 200, "body" => json_encode(["tag_name" => "v2.0.0", "html_url" => ""])]; } }');

        return 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . ' require ' . var_export($this->dir . '/client.php', true) . ';';
    }

    /**
     * Puts a newer release into the cache, so that no request goes to GitHub.
     *
     * @param array<string, mixed> $state
     */
    private function cacheRelease(array $state = []): void
    {
        $cache = $this->cacheDir();
        mkdir($cache, 0700);
        file_put_contents($cache . '/github_release_owner_repo.json', (string) json_encode([
            'expires_at' => time() + 600,
            'data' => ['tag_name' => 'v2.0.0', 'html_url' => 'https://github.com/owner/repo'] + $state,
        ]));
    }

    private function cacheDir(): string
    {
        return $this->dir . '/tmp/osticket-update-check-' . substr(hash('sha256', $this->dir), 0, 16);
    }

    /**
     * @param array<string, string> $server
     * @return array{list<string>, string} Output lines and error log
     */
    private function runBootstrap(string $autoloader, string $script, array $server, string $page): array
    {
        $this->writeScript($autoloader, $script, $server, $page);

        exec(sprintf(
            '%s -d display_errors=0 -d log_errors=1 -d error_log=%s -d sys_temp_dir=%s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->dir . '/error.log'),
            escapeshellarg($this->dir . '/tmp'),
            escapeshellarg($this->dir . '/run.php')
        ), $output, $exitCode);

        $this->assertSame(0, $exitCode);
        $log = $this->dir . '/error.log';

        return [$output, is_file($log) ? (string) file_get_contents($log) : ''];
    }

    /** @param array<string, string> $server */
    private function writeScript(string $autoloader, string $script, array $server, string $page): void
    {
        file_put_contents($this->dir . '/run.php', '<?php'
            . ' define("INCLUDE_DIR", "/osticket/include/");'
            . ' require ' . var_export(__DIR__ . '/Stubs/OsTicketStubs.php', true) . ';'
            . $autoloader
            . ' require ' . var_export($this->dir . '/class.UpdateCheckPlugin.php', true) . ';'
            . ' PluginManager::$installed = ["plugins/a" => new Plugin(7, "plugins/a", "1.0.0")];'
            . ' PluginManager::$info = [INCLUDE_DIR . "plugins/a" => ["url" => "https://github.com/owner/repo"]];'
            . ' $thisstaff = new class { public function getId() { return 1; }'
            . ' public function isValid() { return true; } public function isAdmin() { return true; } };'
            . ' $_SERVER = array_merge($_SERVER, ' . var_export($server + ['SCRIPT_NAME' => $script], true) . ');'
            . ' $level = ob_get_level();'
            . ' (new UpdateCheckPlugin())->bootstrap();'
            . $page);
    }

    private function remove(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $path) {
            is_dir($path) ? $this->remove($path) : unlink($path);
        }
        rmdir($dir);
    }
}
