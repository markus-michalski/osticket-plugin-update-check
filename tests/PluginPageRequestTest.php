<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use Mmd\UpdateCheck\PluginPageRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PluginPageRequest::class)]
class PluginPageRequestTest extends TestCase
{
    /** @param array<string, mixed> $server */
    #[Test]
    #[DataProvider('requestTypes')]
    public function classifiesRequestType(array $server, bool $pjax, bool $plainAjax): void
    {
        $request = new PluginPageRequest($server);

        $this->assertSame($pjax, $request->isPjax());
        $this->assertSame($plainAjax, $request->isPlainAjax());
    }

    /** @return iterable<string, array{array<string, mixed>, bool, bool}> */
    public static function requestTypes(): iterable
    {
        yield 'full page load' => [[], false, false];
        yield 'plain AJAX' => [['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], false, true];
        yield 'plain AJAX, lower case' => [['HTTP_X_REQUESTED_WITH' => 'xmlhttprequest'], false, true];
        yield 'other requested-with value' => [['HTTP_X_REQUESTED_WITH' => 'com.example.app'], false, false];
        yield 'jQuery-pjax' => [
            ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_PJAX' => 'true'],
            true,
            false,
        ];
        yield 'PJAX header only' => [['HTTP_X_PJAX' => 'true'], true, false];
    }
}
