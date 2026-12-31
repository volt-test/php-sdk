<?php

namespace Tests\Support;

/**
 * An app an example runs against: the one in its folder, or a copy that is broken in one way.
 */
final readonly class ExampleApp
{
    /**
     * @param \Closure(Visitor): string $visit looks at the app before the run
     * @param non-empty-string $sees how the answer of $visit starts when the app is as expected
     * @param string|list<string> $prints what the example prints: for a broken app, the reasons of the failure
     * @param array{string, string, string}|null $change the file, a text in it and its replacement
     * @param string $duration how long the test runs, instead of 10 seconds
     */
    public function __construct(
        public \Closure $visit,
        public string $sees,
        public string|array $prints,
        public ?array $change = null,
        public string $duration = '1s',
    ) {
    }
}
