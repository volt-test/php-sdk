<?php

// Installs the engine in a child process, as a parallel test worker or Composer would.
// Usage: php install-engine.php <autoload.php> <mode> <engine source> <download log> [<barrier dir> <workers>]
//   mode:          "ensure" calls Platform::ensureInstalled(); "composer" calls installBinary() with
//                  an event whose IO appends each message to "<download log>.io"
//   engine source: the file the fake downloader copies, in place of GitHub
//   download log:  gets one line per download
//   barrier dir:   each worker writes a file there and waits until <workers> have, so the
//                  installs start together; the downloader then waits 500 ms, so the other
//                  workers reach the lock while it holds it
// Set COMPOSER_VENDOR_DIR to the temp vendor dir. Anything on stdout or stderr is what the SDK printed.

use VoltTest\Platform;

$argv = is_array($_SERVER['argv'] ?? null) ? array_map(static fn (mixed $a): string => is_string($a) ? $a : '', $_SERVER['argv']) : [];
[, $autoload, $mode, $source, $downloadLog, $barrier, $workers] = $argv + ['', '', '', '', '', '', '0'];
require $autoload;

Platform::useDownloader(static function (string $url, string $file) use ($source, $downloadLog, $barrier): void {
    file_put_contents($downloadLog, $url . "\n", FILE_APPEND | LOCK_EX);
    if ($barrier !== '') {
        usleep(500_000);
    }
    if (! copy($source, $file)) {
        throw new RuntimeException("Could not copy $source");
    }
});

if ($barrier !== '') {
    touch($barrier . '/' . getmypid());
    $deadline = microtime(true) + 10;
    while (count(glob($barrier . '/*') ?: []) < (int) $workers) {
        if (microtime(true) > $deadline) {
            exit(4);
        }
        usleep(5_000);
    }
}

if ($mode === 'composer') {
    $io = new class ($downloadLog . '.io') {
        public function __construct(private string $file)
        {
        }

        public function write(string $message): void
        {
            file_put_contents($this->file, $message . "\n", FILE_APPEND);
        }
    };
    $event = new class ($io) {
        public function __construct(private object $io)
        {
        }

        public function getIO(): object
        {
            return $this->io;
        }
    };
    Platform::installBinary($event);
} else {
    Platform::ensureInstalled();
}
