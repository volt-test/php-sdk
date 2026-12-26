<?php

namespace Tests\Support;

trait ChecksTraces
{
    /**
     * Runs $call, which must throw, with the arguments kept in exception traces. Checks that $secret
     * is in no message and in no frame's arguments, for the exception and every previous one. The
     * frames of the unit tests and of PHPUnit are skipped, because they can hold it.
     */
    private function assertThrowsWithoutShowing(string $secret, \Closure $call): \Throwable
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $thrown = null;

        try {
            $call();
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertNotNull($thrown, 'Nothing was thrown');
        $checked = 0;
        $shownBy = [];
        for ($error = $thrown; $error !== null; $error = $error->getPrevious()) {
            $this->assertStringNotContainsString($secret, $error->getMessage());
            foreach ($error->getTrace() as $frame) {
                $class = $frame['class'] ?? '';
                if (str_starts_with($class, 'Tests\\Units\\') || str_starts_with($class, 'PHPUnit\\')) {
                    continue;
                }
                $arguments = $frame['args'] ?? [];
                $checked += str_starts_with($class, 'VoltTest\\') ? count($arguments) : 0;
                if (str_contains(print_r($arguments, true), $secret)) {
                    // An anonymous class, and from PHP 8.4 a closure in one, has a NUL and a path in its name.
                    $shownBy[] = explode("\0", $class)[0] . '::' . explode("\0", $frame['function'])[0];
                }
            }
        }
        $this->assertSame([], $shownBy, 'These frames show the secret');
        $this->assertGreaterThan(0, $checked, 'The trace has no SDK arguments to check');

        return $thrown;
    }
}
