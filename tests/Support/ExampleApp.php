<?php

namespace Tests\Support;

/**
 * What a test expects of an app an example runs on: the practice app in Examples/, or that app with a
 * change.
 */
final readonly class ExampleApp
{
    /**
     * @param \Closure(Visitor): string $visit looks at the app before the run
     * @param non-empty-string $sees how the answer of $visit starts when the app is as expected
     * @param string|list<string> $prints what the example prints: for a broken app, the reasons of the failure
     * @param string $duration how long the test runs, instead of 10 seconds. By default, each user finishes
     *                         one iteration of 1 second or more
     * @param int|null $virtualUsers how many users the test has, instead of the 5 in the example
     */
    public function __construct(
        public \Closure $visit,
        public string $sees,
        public string|array $prints = ', 0 failed',
        public string $duration = '900ms',
        public ?int $virtualUsers = null,
    ) {
    }
}
