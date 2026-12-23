<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use Mmd\UpdateCheck\AssetInjector;
use Mmd\UpdateCheck\PluginListInjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginListInjection::class)]
class PluginListInjectionTest extends TestCase
{
    private const PAGE = '<html><head></head><body></body></html>';
    private const UPDATES = [2 => ['current' => '0.1', 'latest' => '1.0', 'url' => 'https://github.com/a/b']];

    private int $collected = 0;

    private function injection(bool $admin, bool $fragment = false): PluginListInjection
    {
        return new PluginListInjection(
            new AssetInjector(dirname(__DIR__)),
            fn (): bool => $admin,
            function (): array {
                $this->collected++;
                return self::UPDATES;
            },
            $fragment
        );
    }

    #[Test]
    public function injectsForAdmin(): void
    {
        $injection = $this->injection(true);
        $injection->collect();

        $this->assertStringContainsString('__pluginUpdates', $injection->filter(self::PAGE));
    }

    #[Test]
    public function injectsIntoFragmentOnlyInFragmentMode(): void
    {
        $fragment = '<div id="content"></div>';

        $pjax = $this->injection(true, true);
        $pjax->collect();
        $this->assertStringContainsString('__pluginUpdates', $pjax->filter($fragment));

        $fullPage = $this->injection(true);
        $fullPage->collect();
        $this->assertSame($fragment, $fullPage->filter($fragment));
    }

    #[Test]
    public function neitherCollectsNorInjectsWithoutAdmin(): void
    {
        $injection = $this->injection(false);
        $injection->collect();

        $this->assertSame(self::PAGE, $injection->filter(self::PAGE));
        $this->assertSame(0, $this->collected);
    }

    #[Test]
    public function leavesOutputBeforeCollectionUntouched(): void
    {
        $this->assertSame('<html></html>', $this->injection(true)->filter('<html></html>'));
    }

    #[Test]
    public function survivesFailingCollector(): void
    {
        $injection = new PluginListInjection(
            new AssetInjector(dirname(__DIR__)),
            fn (): bool => true,
            fn (): array => throw new \TypeError('boom')
        );
        $log = ini_set('error_log', '/dev/null');
        $injection->collect();
        ini_set('error_log', (string) $log);

        $this->assertSame(self::PAGE, $injection->filter(self::PAGE));
    }
}
