<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs bootstrap() in its own PHP process, because the test process always has
 * the Composer autoloader registered.
 */
#[CoversNothing]
class UpdateCheckPluginBootstrapTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/update-check-bootstrap-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        copy(dirname(__DIR__) . '/class.UpdateCheckPlugin.php', $this->dir . '/class.UpdateCheckPlugin.php');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    #[Test]
    public function pageStillRendersWithoutAutoloader(): void
    {
        file_put_contents($this->dir . '/run.php', sprintf(
            '<?php require %s; require %s;'
            . ' $_SERVER["SCRIPT_NAME"] = "/scp/plugins.php"; $level = ob_get_level();'
            . ' (new UpdateCheckPlugin())->bootstrap();'
            . ' echo "page rendered, buffers: ", ob_get_level() - $level;',
            var_export(__DIR__ . '/Stubs/OsTicketStubs.php', true),
            var_export($this->dir . '/class.UpdateCheckPlugin.php', true)
        ));

        exec(sprintf(
            '%s -d display_errors=0 -d log_errors=1 -d error_log=%s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->dir . '/error.log'),
            escapeshellarg($this->dir . '/run.php')
        ), $output, $exitCode);

        $this->assertSame(['page rendered, buffers: 0'], $output);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString(
            '[UpdateCheck]',
            (string) file_get_contents($this->dir . '/error.log')
        );
    }
}
