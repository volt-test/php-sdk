<?php

namespace Tests\Support;

use RuntimeException;

class LocalServer
{
    private const READY_BODY = '{"status":"ok"}';

    private const MAX_LOG_IN_MESSAGE = 2048;

    /** @var resource|null */
    private $process;

    private ?int $port = null;

    private ?string $log = null;

    /**
     * @param string $script the router script; it runs in its own folder
     * @param string|null $readyBody what the script answers to "/"; null when it answers something else,
     *                               and then start() sends it no request
     * @param array<string, string> $ini php.ini settings by name, without characters that php.ini treats
     *                                   specially, such as "~"
     */
    public function __construct(
        private readonly string $script = __DIR__ . '/../fixtures/server.php',
        private readonly ?string $readyBody = self::READY_BODY,
        private readonly array $ini = [],
    ) {
    }

    /**
     * Starts `php -S` with the script. Pass a port only when testing this helper.
     */
    public function start(?int $port = null): void
    {
        $this->stop();

        $this->port = $port ?? $this->findFreePort();

        // Windows lets php -S bind a port another socket already holds.
        if (PHP_OS_FAMILY === 'Windows' && $this->portAcceptsConnections($this->port)) {
            throw new RuntimeException('Local server port ' . $this->port . ' is already in use');
        }

        $log = tempnam(sys_get_temp_dir(), 'volt-test-server-');

        if ($log === false) {
            throw new RuntimeException('Could not create the local server log file');
        }

        $this->log = $log;

        // The server writes a line for every request. A pipe that nobody reads
        // fills up after about 64 KiB and the server then stops answering, so
        // both streams go to a file. Both append, so they don't overwrite each other.
        $process = proc_open(
            [PHP_BINARY, ...$this->iniOptions(), '-S', '127.0.0.1:' . $this->port, $this->script],
            [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']],
            $pipes,
            dirname($this->script)
        );

        if (! is_resource($process)) {
            $this->stop();

            throw new RuntimeException('Could not start the local server');
        }

        $this->process = $process;

        $this->waitUntilReady($process, $log);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            // A process that already exited has been reaped, and its pid may
            // belong to someone else now.
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process);
            }

            proc_close($this->process);
            $this->process = null;
        }

        if ($this->log !== null) {
            if (is_file($this->log)) {
                unlink($this->log);
            }

            $this->log = null;
        }
    }

    public function url(): string
    {
        if ($this->port === null) {
            throw new RuntimeException('The local server has no port yet; call start() first');
        }

        return 'http://127.0.0.1:' . $this->port;
    }

    /**
     * The file that holds the server's output, or null when the server is not running.
     */
    public function logFile(): ?string
    {
        return $this->log;
    }

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * @return list<string>
     */
    private function iniOptions(): array
    {
        $options = [];
        foreach ($this->ini as $name => $value) {
            array_push($options, '-d', $name . '=' . $value);
        }

        return $options;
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

    private function portAcceptsConnections(int $port): bool
    {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);

        if ($connection === false) {
            return false;
        }

        fclose($connection);

        return true;
    }

    /**
     * @param resource $process
     */
    private function waitUntilReady($process, string $log): void
    {
        $deadline = microtime(true) + 5;
        $context = stream_context_create(['http' => ['timeout' => 0.5]]);

        // Another process can take the port before `php -S` binds it, and it may
        // even answer like our fixture. `php -S` writes this line only once it
        // holds the port, so seeing it in our own log proves the port is ours.
        $started = 'Development Server (' . $this->url() . ') started';

        while (true) {
            if (! proc_get_status($process)['running']) {
                $this->failToStart('Local server stopped: ');
            }

            if (str_contains((string) @file_get_contents($log, false, null, 0, 4096), $started)
                && ($this->readyBody === null || @file_get_contents($this->url(), false, $context) === $this->readyBody)) {
                return;
            }

            if (microtime(true) > $deadline) {
                $this->failToStart('Local server did not start in time: ');
            }

            usleep(50000);
        }
    }

    private function failToStart(string $message): never
    {
        $output = $this->logTail();
        $this->stop();

        throw new RuntimeException($message . ($output !== '' ? $output : 'no output'));
    }

    private function logTail(): string
    {
        if ($this->log === null) {
            return '';
        }

        clearstatcache(true, $this->log);
        $size = (int) @filesize($this->log);
        $offset = max(0, $size - self::MAX_LOG_IN_MESSAGE);
        $tail = (string) @file_get_contents($this->log, false, null, $offset);

        if ($offset > 0) {
            // Start at a whole line.
            $newline = strpos($tail, "\n");

            return '...' . trim($newline === false ? $tail : substr($tail, $newline + 1));
        }

        return trim($tail);
    }
}
