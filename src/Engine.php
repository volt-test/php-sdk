<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineInstallException;

/**
 * The engine binary a test runs on. Pass one to VoltTest::engine().
 *
 * Example: $test->engine(Engine::at('/usr/local/bin/volt-test'))
 */
final class Engine
{
    private const BINARY_ENV = 'VOLTTEST_BINARY';

    private const FOUND_ON_PATH = 'PATH';

    private const BINARY_NAME = 'volt-test';

    private function __construct(private readonly ?string $path)
    {
    }

    /**
     * The engine binary at the given path. The path is not checked until the test runs.
     *
     * Example: $test->engine(Engine::at('/usr/local/bin/volt-test'))
     *
     * @throws ConfigException when the path is blank
     */
    public static function at(string $path): self
    {
        if (trim($path) === '') {
            throw new ConfigException('Engine::at() needs the path of the engine binary, got an empty string');
        }

        return new self($path);
    }

    /**
     * The engine binary found when the test runs, not when locate() is called. The first match wins:
     *
     * 1. VOLTTEST_BINARY, when set and not empty. It must name an executable file; otherwise run() throws
     *    a ConfigException and nothing else is tried. A relative path is read from the working directory
     *    and run by its real path.
     * 2. The first `volt-test` (`volt-test.exe` on Windows) in a PATH directory. Empty PATH entries
     *    are skipped, so the working directory is never searched, and so is the engine in
     *    `vendor/bin`, which step 3 handles.
     * 3. The engine the SDK installs in `vendor/bin`. When it is missing or another version, run()
     *    downloads it first and checks its SHA-256; when that fails, run() throws an
     *    EngineInstallException. The line of run() on stderr shows the download.
     *
     * With an engine from VOLTTEST_BINARY or PATH that is too old for this SDK or gives no version
     * report, run() throws an UnsupportedByEngineException that names where it was found; with one that
     * doesn't answer in time, a ConfigException. The SDK never falls back to another engine.
     *
     * Example: $test->engine(Engine::locate())
     */
    public static function locate(): self
    {
        return new self(null);
    }

    /**
     * The binary path. For locate(), this looks the engine up as locate() describes and installs it
     * when `vendor/bin` is used and holds no engine of the pinned version.
     *
     * @internal
     *
     * @throws ConfigException when VOLTTEST_BINARY is set but is not an executable file
     * @throws EngineInstallException when locate() has to install the engine and can't
     */
    public function binaryPath(): string
    {
        return $this->resolve()[0];
    }

    /**
     * The binary path, and where locate() found it: 'VOLTTEST_BINARY', 'PATH', or null for
     * Engine::at() and `vendor/bin`.
     *
     * @internal
     *
     * @param (\Closure(string, string, int, int): void)|null $onDownload as Platform::install() calls it
     *
     * @return array{string, 'VOLTTEST_BINARY'|'PATH'|null}
     *
     * @throws ConfigException when VOLTTEST_BINARY is set but is not an executable file
     * @throws EngineInstallException when locate() has to install the engine and can't
     */
    public function resolve(?\Closure $onDownload = null): array
    {
        if ($this->path !== null) {
            return [$this->path, null];
        }

        $windows = Platform::osFamily() === 'Windows';

        $fromEnv = getenv(self::BINARY_ENV);
        if (is_string($fromEnv) && $fromEnv !== '') {
            // The real path, so the file checked is the one that runs: a bare name passed to the
            // process would be looked up on PATH instead.
            $binary = realpath($fromEnv);
            if ($binary === false || ! self::isExecutableFile($binary, $windows)) {
                throw new ConfigException(sprintf(
                    '%s is set to "%s", which is not an executable file. Point it at the VoltTest engine '
                    . 'binary, or unset it to use the engine on PATH or the one the SDK installs.',
                    self::BINARY_ENV,
                    $fromEnv
                ));
            }

            return [$binary, self::BINARY_ENV];
        }

        $onPath = self::findOnPath($windows);
        if ($onPath !== null) {
            return [$onPath, self::FOUND_ON_PATH];
        }

        return [Platform::install(onDownload: $onDownload), null];
    }

    /**
     * The first engine in a PATH directory other than the one in `vendor/bin`, or null.
     * Walked here rather than with a shell or Symfony's ExecutableFinder, which both treat an empty
     * entry as the working directory.
     */
    private static function findOnPath(bool $windows): ?string
    {
        $path = getenv('PATH');
        if ($windows && (! is_string($path) || $path === '')) {
            $path = getenv('Path');
        }
        if (! is_string($path) || $path === '') {
            return null;
        }

        $name = self::BINARY_NAME . ($windows ? '.exe' : '');
        foreach (explode($windows ? ';' : PATH_SEPARATOR, $path) as $dir) {
            if ($windows) {
                $dir = trim($dir, '"');
            }
            if ($dir === '') {
                continue;
            }

            $candidate = rtrim($dir, $windows ? '/\\' : '/') . DIRECTORY_SEPARATOR . $name;
            if (! self::isExecutableFile($candidate, $windows)) {
                continue;
            }

            // Composer puts its bin directory on PATH for scripts; an old engine there is replaced, not reported.
            if (! self::isComposerBinary($candidate, $windows)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function isComposerBinary(string $candidate, bool $windows): bool
    {
        try {
            $installed = realpath(Platform::getBinaryPath());
        } catch (EngineInstallException) {
            return false;
        }
        $found = realpath($candidate);
        if ($installed === false || $found === false) {
            return false;
        }

        return $windows ? strcasecmp($installed, $found) === 0 : $installed === $found;
    }

    private static function isExecutableFile(string $path, bool $windows): bool
    {
        // Silenced: both warn about a folder that open_basedir hides.
        return @is_file($path) && ($windows || @is_executable($path));
    }
}
