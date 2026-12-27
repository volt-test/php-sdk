<?php

namespace VoltTest;

/**
 * Where the steps added through a Steps object come from. It never holds the included object, which
 * can hold a secret: exception traces print this one.
 *
 * @internal
 */
final readonly class StepsOrigin
{
    /**
     * @param string|null $folder where a relative multipart file path is read from; null for the current directory
     * @param string $prefix the text in front of each name, such as 'Auth: '; empty for none
     * @param list<class-string<SharedSteps>> $including the classes whose steps are being included, outermost first
     * @param int $namesBefore how many names the scenario had when the include() of the last one began
     */
    public function __construct(
        public ?string $folder = null,
        public string $prefix = '',
        public array $including = [],
        public int $namesBefore = 0,
    ) {
    }
}
