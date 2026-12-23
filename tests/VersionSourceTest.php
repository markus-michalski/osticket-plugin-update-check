<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
class VersionSourceTest extends TestCase
{
    /** A second version string in a file header goes stale with the next release. */
    #[Test]
    public function onlyThePluginMetadataStatesTheVersion(): void
    {
        $root = dirname(__DIR__);
        $files = array_merge(glob($root . '/*.php') ?: [], glob($root . '/src/*') ?: [], glob($root . '/assets/*') ?: []);

        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('@version', (string) file_get_contents($file), $file);
        }
    }
}
