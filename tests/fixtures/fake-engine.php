<?php

// A stand-in for the engine binary, run as `php fake-engine.php <script> <engine arguments>`.
// <script> is base64 JSON:
//   version:    {"exit": int, "stdout": string} answered to --version (default: a 2.0 engine)
//   steps:      list of {"stdout": string} | {"stderr": string} | {"sleep_ms": int}, run in order
//   exit:       the exit code of a run (default 0)
//   stdin_file: where to save the definition read from stdin
//   env_file:   where to write the variables named in env, as JSON (false when not set)

$argv = is_array($_SERVER['argv'] ?? null) ? array_values(array_map(static fn (mixed $a): string => is_string($a) ? $a : '', $_SERVER['argv'])) : [];
$script = json_decode((string) base64_decode($argv[1] ?? '', true), true);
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
    exit($int($version['exit'] ?? 0));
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

foreach ($map($script['steps'] ?? []) as $step) {
    $step = $map($step);
    if (isset($step['stdout'])) {
        fwrite(STDOUT, $text($step['stdout']));
        fflush(STDOUT);
    }
    if (isset($step['stderr'])) {
        fwrite(STDERR, $text($step['stderr']));
        fflush(STDERR);
    }
    if (isset($step['sleep_ms'])) {
        usleep(max(0, $int($step['sleep_ms'])) * 1000);
    }
}

exit($int($script['exit'] ?? 0));
