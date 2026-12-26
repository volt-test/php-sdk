<?php

// A stand-in for the engine binary, run as `php fake-engine.php <script file> <engine arguments>`.
// <script file> holds JSON:
//   version:     {"exit": int, "stdout": string, "stderr": string} answered to --version
//                (default: a 2.0 engine)
//   steps:       list of {"stdout": string} | {"stderr": string} | {"sleep_ms": int}
//                | {"touch": path} | {"wait_signal_ms": int}, run in order
//   exit:        the exit code of a run (default 0)
//   stdin_file:  where to save the definition read from stdin
//   argv_file:   gets one line per run: the engine arguments as a JSON list
//   env_file:    where to write the variables named in env, as JSON (false when not set)
// Signal mode (needs pcntl), for the stop tests:
//   signal_file: records each SIGINT and SIGTERM received as "<signo> <unix time>" lines
//   pid_file:    gets the pid once the handlers are installed and stdin is read
//   on_signal:   steps run instead of the rest of steps once a wait_signal_ms step sees a signal,
//                including one received earlier; then the run exits with signal_exit (default 130)
// Sleeps run to their end even when a signal arrives.

$argv = is_array($_SERVER['argv'] ?? null) ? array_values(array_map(static fn (mixed $a): string => is_string($a) ? $a : '', $_SERVER['argv'])) : [];
$scriptFile = $argv[1] ?? '';
$script = $scriptFile !== '' && is_file($scriptFile) ? json_decode((string) file_get_contents($scriptFile), true) : null;
if (! is_array($script)) {
    fwrite(STDERR, "fake-engine: bad script\n");
    exit(99);
}
$arguments = array_slice($argv, 2);

/** @return array<array-key, mixed> */
$map = static fn (mixed $value): array => is_array($value) ? $value : [];
$text = static fn (mixed $value): string => is_string($value) ? $value : '';
$int = static fn (mixed $value): int => is_int($value) ? $value : 0;

if (in_array('--version', $arguments, true)) {
    $version = $map($script['version'] ?? [
        'exit' => 0,
        'stdout' => '{"engine_version":"2.0.0-preview.1","protocol_version":2,"supported_schema_versions":["1","2.0"]}' . "\n",
    ]);
    fwrite(STDOUT, $text($version['stdout'] ?? ''));
    fwrite(STDERR, $text($version['stderr'] ?? ''));
    exit($int($version['exit'] ?? 0));
}

if (isset($script['argv_file'])) {
    file_put_contents($text($script['argv_file']), json_encode($arguments) . "\n", FILE_APPEND);
}

$signalled = false;
if (isset($script['signal_file'])) {
    if (! function_exists('pcntl_signal') || ! function_exists('pcntl_async_signals')) {
        fwrite(STDERR, "fake-engine: signal mode needs pcntl\n");
        exit(98);
    }
    $signalFile = $text($script['signal_file']);
    $record = static function (int $signo) use ($signalFile, &$signalled): void {
        $signalled = true;
        file_put_contents($signalFile, sprintf("%d %.6f\n", $signo, microtime(true)), FILE_APPEND);
    };
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, $record);
    pcntl_signal(SIGTERM, $record);
}

$stdin = (string) stream_get_contents(STDIN);
if (isset($script['stdin_file'])) {
    file_put_contents($text($script['stdin_file']), $stdin);
}
if (isset($script['env_file'])) {
    $env = [];
    foreach ($map($script['env'] ?? []) as $name) {
        $env[$text($name)] = getenv($text($name));
    }
    file_put_contents($text($script['env_file']), json_encode($env));
}
if (isset($script['pid_file'])) {
    file_put_contents($text($script['pid_file']), (string) getmypid());
}

$sleep = static function (int $ms, bool $untilSignal = false) use (&$signalled): void {
    $deadline = microtime(true) + max(0, $ms) / 1000;
    while (($left = $deadline - microtime(true)) > 0 && ! ($untilSignal && $signalled)) {
        usleep((int) min(10000, $left * 1_000_000));
    }
};

/** @param array<array-key, mixed> $steps */
$run = static function (array $steps) use ($map, $text, $int, $sleep, &$signalled): bool {
    foreach ($steps as $step) {
        $step = $map($step);
        if (isset($step['stdout'])) {
            fwrite(STDOUT, $text($step['stdout']));
            fflush(STDOUT);
        }
        if (isset($step['stderr'])) {
            fwrite(STDERR, $text($step['stderr']));
            fflush(STDERR);
        }
        if (isset($step['touch'])) {
            touch($text($step['touch']));
        }
        if (isset($step['sleep_ms'])) {
            $sleep($int($step['sleep_ms']));
        }
        if (isset($step['wait_signal_ms'])) {
            $sleep($int($step['wait_signal_ms']), true);
            if ($signalled) {
                return true;
            }
        }
    }

    return false;
};

if ($run($map($script['steps'] ?? []))) {
    $run($map($script['on_signal'] ?? []));
    exit(isset($script['signal_exit']) ? $int($script['signal_exit']) : 130);
}

exit($int($script['exit'] ?? 0));
