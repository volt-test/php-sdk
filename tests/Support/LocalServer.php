<?php

namespace Tests\Support;

use RuntimeException;

class LocalServer
{
    /** @var resource|null */
    private $process;

    private int $port;

    public function start(): void
    {
        $this->port = $this->findFreePort();

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, __DIR__ . '/../fixtures/server.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the local server');
        }

        $this->process = $process;

        $this->waitUntilReady();
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
    }

    public function url(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    public function __destruct()
    {
        $this->stop();
    }

    private function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        
        if ($socket === false) {
            throw new RuntimeException('Could not find a free port');
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        if ($name === false) {
            throw new RuntimeException('Could not read the free port');
        }

        $port = strrchr($name, ':');

        if ($port === false) {
            throw new RuntimeException('Could not read the free port');
        }

        return (int) substr($port, 1);
    }

    private function waitUntilReady(): void
    {
        $deadline = microtime(true) + 5;

        while (true) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);

            if ($connection !== false) {
                fclose($connection);

                return;
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException('Local server did not start in time');
            }

            usleep(50000);
        }
    }
}
