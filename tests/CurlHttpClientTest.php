<?php

declare(strict_types=1);

namespace Mmd\UpdateCheck\Tests;

use Mmd\UpdateCheck\CurlHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Sends real requests to PHP's built-in web server on the loopback interface.
 */
#[CoversClass(CurlHttpClient::class)]
class CurlHttpClientTest extends TestCase
{
    private const ROUTER = <<<'PHP'
        <?php
        switch ($_SERVER['REQUEST_URI']) {
            case '/ok':
                echo 'token: ' . ($_SERVER['HTTP_X_TEST'] ?? 'none');
                break;
            case '/moved':
                header('Location: /ok', true, 301);
                break;
            case '/truncated':
                header('Content-Length: 1000');
                echo 'short';
                break;
            default:
                http_response_code(404);
                echo 'not here';
        }
        PHP;

    /** @var resource|null */
    private $server = null;
    private string $router = '';

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        if ($this->router !== '') {
            unlink($this->router);
        }
    }

    #[Test]
    public function returnsStatusAndBodyAndSendsTheHeaders(): void
    {
        $this->assertSame(
            ['status' => 200, 'body' => 'token: abc'],
            (new CurlHttpClient())->get($this->startServer() . '/ok', ['X-Test: abc'])
        );
    }

    #[Test]
    public function returnsStatusAndBodyOfAnErrorResponse(): void
    {
        $this->assertSame(
            ['status' => 404, 'body' => 'not here'],
            (new CurlHttpClient())->get($this->startServer() . '/missing', [])
        );
    }

    #[Test]
    public function followsRedirects(): void
    {
        $this->assertSame(
            ['status' => 200, 'body' => 'token: none'],
            (new CurlHttpClient())->get($this->startServer() . '/moved', [])
        );
    }

    #[Test]
    public function returnsNullForATruncatedBody(): void
    {
        $this->assertNull((new CurlHttpClient())->get($this->startServer() . '/truncated', []));
    }

    #[Test]
    public function returnsNullWhenTheConnectionFails(): void
    {
        $this->assertNull((new CurlHttpClient())->get('http://127.0.0.1:1/', ['Accept: application/json']));
    }

    /** @return string Base URL of the running server */
    private function startServer(): string
    {
        $this->router = (string) tempnam(sys_get_temp_dir(), 'update-check-router-');
        file_put_contents($this->router, self::ROUTER);

        // Port 0 lets the system choose a free port
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $server = proc_open(
            [PHP_BINARY, '-S', $address, $this->router],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        $this->assertNotFalse($server);
        $this->server = $server;

        $deadline = microtime(true) + 5;
        do {
            $connection = @stream_socket_client('tcp://' . $address, $errorCode, $error, 1);
            if ($connection !== false) {
                fclose($connection);
                return 'http://' . $address;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        $this->fail('The built-in web server did not start: ' . $error);
    }
}
