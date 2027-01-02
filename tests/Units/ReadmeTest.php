<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;

class ReadmeTest extends TestCase
{
    /**
     * EngineExamplesSmokeTest runs the file, so this is what shows that the code in the README works.
     */
    public function testFirstTestIsTheOneInExamples(): void
    {
        $root = dirname(__DIR__, 2);

        $found = preg_match('/^```php\n(.*?)^```$/ms', (string) file_get_contents($root . '/README.md'), $block);

        $this->assertSame(1, $found, 'README.md has no PHP code');
        $this->assertSame(
            file_get_contents($root . '/Examples/shop-test.php'),
            $block[1],
            'The first PHP code in README.md and Examples/shop-test.php must be the same'
        );
    }
}
