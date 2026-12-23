<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use Mmd\UpdateCheck\CurlHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CurlHttpClient::class)]
class CurlHttpClientTest extends TestCase
{
    #[Test]
    public function returnsNullWhenTheConnectionFails(): void
    {
        $this->assertNull((new CurlHttpClient())->get('http://127.0.0.1:1/', ['Accept: application/json']));
    }
}
