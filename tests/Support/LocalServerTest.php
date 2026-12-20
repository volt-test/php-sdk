<?php

namespace Tests\Support;

use PHPUnit\Framework\TestCase;
use RuntimeException;

class LocalServerTest extends TestCase
{
    private const FIXTURE_BODY = '{"status":"ok"}';

    public function testServesMoreRequestsThanAPipeBufferOfLogs(): void
    {
        $server = new LocalServer();
        $server->start();
        $context = stream_context_create(['http' => ['timeout' => 2]]);

        try {
            for ($i = 1; $i <= 1000; $i++) {
                $body = @file_get_contents($server->url(), false, $context);

                $this->assertSame(self::FIXTURE_BODY, $body, "Request {$i} got no answer from the local server");
            }
        } finally {
            $server->stop();
        }
    }

    public function testStartFailsWhenASilentProcessHoldsThePort(): void
    {
        $this->skipWhereABoundPortCanBeBoundAgain();
        // Accepts TCP connections but never answers.
        $stranger = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($stranger);
        $port = $this->portOf($stranger);

        try {
            $error = $this->startError(new LocalServer(), $port);
        } finally {
            fclose($stranger);
        }

        $this->assertNotNull($error, 'start() returned while another process holds the port');
        $this->assertStringStartsWith('Local server stopped: ', $error->getMessage());
        $this->assertStringContainsString('Address already in use', $error->getMessage());
        $this->assertSame([], $this->serverProcesses($port));
    }

    public function testStartFailsWhenAnotherFixtureServerHoldsThePort(): void
    {
        $this->skipWhereABoundPortCanBeBoundAgain();
        // Answers exactly like our fixture, so only the start line in our own
        // log can tell the two servers apart.
        $stranger = new LocalServer();
        $stranger->start();
        $port = (int) parse_url($stranger->url(), PHP_URL_PORT);

        try {
            $error = $this->startError(new LocalServer(), $port);

            $this->assertNotNull($error, 'start() returned while another fixture server holds the port');
            $this->assertStringStartsWith('Local server stopped: ', $error->getMessage());
            $this->assertStringContainsString('Address already in use', $error->getMessage());
            $this->assertSame(self::FIXTURE_BODY, @file_get_contents($stranger->url()), 'The other server was disturbed');
            $this->assertCount(1, $this->serverProcesses($port), 'Only the other server should hold the port');
        } finally {
            $stranger->stop();
        }
    }

    public function testStopLeavesNoProcessAndNoLogFile(): void
    {
        $server = new LocalServer();
        $server->start();
        $port = (int) parse_url($server->url(), PHP_URL_PORT);
        $log = $server->logFile();

        $this->assertIsString($log);
        $this->assertFileExists($log);
        $this->assertTrue($this->accepts($port), 'The server should accept connections while running');

        $server->stop();

        $this->assertNull($server->logFile());
        $this->assertFileDoesNotExist($log);
        $this->assertFalse($this->accepts($port), 'Something still accepts connections after stop()');
    }

    public function testStartAgainStopsTheFirstServer(): void
    {
        $server = new LocalServer();
        $server->start();
        $firstPort = (int) parse_url($server->url(), PHP_URL_PORT);
        $firstLog = $server->logFile();
        $this->assertIsString($firstLog);

        try {
            $server->start();

            $this->assertFileDoesNotExist($firstLog);
            $this->assertFalse($this->accepts($firstPort), 'The first server still runs after a second start()');
        } finally {
            $server->stop();
        }
    }

    public function testUrlBeforeStartThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('call start() first');

        (new LocalServer())->url();
    }

    private function skipWhereABoundPortCanBeBoundAgain(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows lets php -S bind a port another socket holds (SO_REUSEADDR), so there is no "Address already in use" to detect');
        }
    }

    private function startError(LocalServer $server, int $port): ?RuntimeException
    {
        try {
            $server->start($port);
        } catch (RuntimeException $e) {
            return $e;
        }

        return null;
    }

    private function accepts(int $port): bool
    {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);

        if ($connection === false) {
            return false;
        }

        fclose($connection);

        return true;
    }

    /**
     * @param resource $socket
     */
    private function portOf($socket): int
    {
        $name = stream_socket_get_name($socket, false);
        $this->assertIsString($name);

        return (int) substr((string) strrchr($name, ':'), 1);
    }

    /**
     * Lists the `php -S` processes bound to the port. Call it last in a test:
     * it skips the test when `ps` is missing, as in the php:*-cli Docker images.
     *
     * @return list<string>
     */
    private function serverProcesses(int $port): array
    {
        $ps = shell_exec('ps -axww -o pid= -o command= 2>/dev/null');

        if (! is_string($ps) || trim($ps) === '') {
            $this->markTestSkipped('The process check needs `ps`, which is not installed');
        }

        $needle = '-S 127.0.0.1:' . $port . ' ';

        return array_values(array_filter(
            explode("\n", $ps),
            static fn (string $line): bool => str_contains($line, $needle),
        ));
    }
}
