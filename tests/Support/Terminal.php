<?php

namespace Tests\Support;

/**
 * Runs a command in a terminal of its own, on Linux and macOS. Symfony's setPty() leaves stderr a
 * pipe, and the line of a running test goes to stderr.
 */
final class Terminal
{
    /**
     * Runs the command to its end.
     *
     * @param list<string> $command
     * @param array<string, string> $env
     * @param string|null $stdout a file for stdout, as in "php test.php > file"; null is the terminal
     * @param (\Closure(string, int): void)|null $watch called often, with the output so far and the process id
     *
     * @return array{string, int} what the terminal got, and the exit code
     */
    public static function run(array $command, array $env = [], ?string $stdout = null, ?\Closure $watch = null, float $timeout = 30): array
    {
        $inherited = getenv();
        unset($inherited['CI'], $inherited['NO_COLOR']);
        $process = proc_open(
            $command,
            [['pipe', 'r'], $stdout === null ? ['pty'] : ['file', $stdout, 'w'], ['pty']],
            $pipes,
            null,
            $env + ['TERM' => 'xterm'] + $inherited
        );
        if (! is_resource($process)) {
            throw new \RuntimeException('Could not start the command in a terminal');
        }

        // Pipe 1 is the same terminal.
        stream_set_blocking($pipes[2], false);
        $output = '';
        $deadline = microtime(true) + $timeout;
        do {
            $status = proc_get_status($process);
            // Silenced: Linux reports an error once the other side is closed.
            while (($read = (string) @fread($pipes[2], 8192)) !== '') {
                $output .= $read;
            }
            if ($watch !== null && $status['running']) {
                $watch($output, $status['pid']);
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);

                throw new \RuntimeException("The command did not end in {$timeout} s: {$output}");
            }
            usleep(5000);
        } while ($status['running']);
        array_map(fclose(...), $pipes);
        proc_close($process);

        return [$output, $status['exitcode']];
    }

    /**
     * What is on the screen in the end, without colors and without spaces at the end of a line.
     */
    public static function screen(string $output): string
    {
        $lines = [''];
        $row = $column = 0;
        preg_match_all('~\e\[[0-9;?]*[A-Za-z]|[\r\n]|[^\e\r\n]+~', $output, $matches);
        foreach ($matches[0] as $part) {
            if ($part === "\r") {
                $column = 0;
            } elseif ($part === "\n") {
                $lines[++$row] ??= '';
            } elseif ($part === "\e[K") {
                $lines[$row] = substr($lines[$row], 0, $column);
            } elseif ($part[0] !== "\e") {
                $lines[$row] = substr_replace(str_pad($lines[$row], $column), $part, $column, strlen($part));
                $column += strlen($part);
            }
        }

        return implode("\n", array_map(rtrim(...), $lines));
    }

    /**
     * Each text the line on stderr had, in order.
     *
     * @return list<string>
     */
    public static function lines(string $output): array
    {
        preg_match_all('~\r\e\[\?7l([^\e\r\n]*)\e\[K\e\[\?7h~', $output, $matches);

        return $matches[1];
    }
}
