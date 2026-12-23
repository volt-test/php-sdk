<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Runs tests/fixtures/raw-server.php, which logs each request's header lines as received.
 */
class RawServer
{
    /** @var resource|null */
    private $process;

    private ?string $dir = null;

    private ?int $port = null;

    public function start(): void
    {
        $this->stop();
        $dir = sys_get_temp_dir() . '/volt-test-raw-server-' . bin2hex(random_bytes(6));
        if (! mkdir($dir)) {
            throw new RuntimeException('Could not create the raw server directory');
        }
        $this->dir = $dir;

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../fixtures/raw-server.php', $dir . '/requests.log', $dir . '/port'],
            [['pipe', 'r'], ['file', $dir . '/output.log', 'a'], ['file', $dir . '/output.log', 'a']],
            $pipes
        );
        if (! is_resource($process)) {
            $this->stop();

            throw new RuntimeException('Could not start the raw server');
        }
        $this->process = $process;

        $deadline = microtime(true) + 10;
        while (! is_file($dir . '/port')) {
            if (microtime(true) > $deadline || ! proc_get_status($process)['running']) {
                $output = (string) @file_get_contents($dir . '/output.log');
                $this->stop();

                throw new RuntimeException('The raw server did not start: ' . $output);
            }
            usleep(20000);
        }
        $this->port = (int) file_get_contents($dir . '/port');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process);
            }
            proc_close($this->process);
            $this->process = null;
        }
        if ($this->dir !== null) {
            foreach (['requests.log', 'port', 'port.tmp', 'output.log'] as $file) {
                if (is_file($this->dir . '/' . $file)) {
                    unlink($this->dir . '/' . $file);
                }
            }
            @rmdir($this->dir);
            $this->dir = null;
        }
        $this->port = null;
    }

    public function url(): string
    {
        if ($this->port === null) {
            throw new RuntimeException('The raw server has no port yet; call start() first');
        }

        return 'http://127.0.0.1:' . $this->port;
    }

    /**
     * The requests so far, in the order they arrived: the request line and the header lines.
     *
     * @return list<array{request: string, headers: list<string>}>
     */
    public function requests(): array
    {
        if ($this->dir === null) {
            throw new RuntimeException('The raw server is not running');
        }
        $requests = [];
        foreach (file($this->dir . '/requests.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($request) || ! is_string($request['request'] ?? null) || ! is_array($request['headers'] ?? null)) {
                throw new RuntimeException('The raw server logged a request it could not read');
            }
            $headers = [];
            foreach ($request['headers'] as $header) {
                $headers[] = is_string($header) ? $header : throw new RuntimeException('The raw server logged a header it could not read');
            }
            $requests[] = ['request' => $request['request'], 'headers' => $headers];
        }

        return $requests;
    }

    public function __destruct()
    {
        $this->stop();
    }
}
