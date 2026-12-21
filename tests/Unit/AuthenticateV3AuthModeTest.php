<?php

declare(strict_types=1);

namespace Test\Unit;

use MagDv\Diadoc\Auth\AuthenticateV3AuthMode;
use MagDv\Diadoc\DiadocApi;
use PHPUnit\Framework\TestCase;

final class AuthenticateV3AuthModeTest extends TestCase
{
    public function testHandleUnauthorizedWithoutCredentialsDropsToken(): void
    {
        $mode = new AuthenticateV3AuthMode('dd-client');
        $mode->setToken('stale-token');

        self::assertSame('stale-token', $mode->getToken());
        self::assertFalse($mode->handleUnauthorized());
        self::assertNull($mode->getToken());
    }

    public function testRequestIsRetriedAfterReauthentication(): void
    {
        $port = $this->findFreePort();
        $router = $this->createRouter();
        $logFile = $router . '.log';
        $baseUrl = \sprintf('http://127.0.0.1:%d', $port);
        $process = $this->startServer($port, $router);

        try {
            $mode = new AuthenticateV3AuthMode(
                ddauthApiClientId: 'dd-client',
                login: 'login',
                password: 'password',
                serviceUrl: $baseUrl,
            );
            $api = DiadocApi::create($mode, $baseUrl);
            $api->setLegacyToken('stale-token');

            $content = $api->getEntityContent('box', 'message', 'entity');

            self::assertSame('document-content', $content);
            self::assertSame('fresh-token', $api->getToken());

            $calls = \file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::assertSame(
                [
                    '/V4/GetEntityContent stale',
                    '/V3/Authenticate -',
                    '/V4/GetEntityContent fresh',
                ],
                $calls
            );
        } finally {
            \proc_terminate($process);
            \proc_close($process);
            @\unlink($router);
            @\unlink($logFile);
        }
    }

    /**
     * @return resource
     */
    private function startServer(int $port, string $router)
    {
        $process = \proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [
                0 => ['pipe', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
            ],
            $pipes
        );

        self::assertIsResource($process, 'Не удалось запустить фейковый сервер Диадока');
        $this->waitForServer($port);

        return $process;
    }

    private function waitForServer(int $port, float $timeoutSeconds = 5.0): void
    {
        $deadline = \microtime(true) + $timeoutSeconds;
        while (\microtime(true) < $deadline) {
            $fp = @\fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($fp !== false) {
                \fclose($fp);

                return;
            }
            \usleep(50_000);
        }

        self::fail('Фейковый сервер Диадока не поднялся на порту ' . $port);
    }

    private function findFreePort(): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($socket, $errstr);

        $name = \stream_socket_get_name($socket, false);
        \fclose($socket);
        self::assertIsString($name, $errstr);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }

    private function createRouter(): string
    {
        $router = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'diadoc-router-' . \uniqid('', true) . '.php';
        $script = <<<'PHP'
<?php
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$headers = function_exists('getallheaders') ? getallheaders() : [];
$auth = (string) ($headers['Authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? '');

if (str_contains($auth, 'ddauth_token=fresh-token')) {
    $token = 'fresh';
} elseif (str_contains($auth, 'ddauth_token=stale-token')) {
    $token = 'stale';
} else {
    $token = '-';
}

file_put_contents(__FILE__ . '.log', $path . ' ' . $token . \PHP_EOL, FILE_APPEND);

if ($path === '/V3/Authenticate') {
    echo 'fresh-token';

    return true;
}

if ($token === 'fresh') {
    echo 'document-content';

    return true;
}

http_response_code(401);
echo '{"error":"Invalid auth token"}';

return true;
PHP;
        \file_put_contents($router, $script);

        return $router;
    }
}
