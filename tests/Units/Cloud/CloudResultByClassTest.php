<?php

namespace Tests\Units\Cloud;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Scenarios\BaseScenario;
use Tests\Scenarios\ClosureScenario;
use VoltTest\Exceptions\RunFailedException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * Result::scenario() with a scenario class, on the recorded results of cloud runs. Their scenarios
 * are Zeta, Alpha and Extra.
 */
class CloudResultByClassTest extends CloudTestCase
{
    public function testACloudResultIsFoundByClass(): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $test = $this->on($manager, VoltTest::create('T')->scenarios([self::scenario('Zeta')]));

        // The client has the test as it was at cloud(), so neither Alpha nor Extra belongs to its class.
        $client = $test->cloud(self::KEY);
        $test->scenarios([self::scenario('Alpha')]);
        $run = $client->dispatch();
        $definition = $manager->getWrittenInput();
        $test->scenarios([self::scenario('Extra')]);
        $manager->setMockOutput(self::fixture('document-completed-passed.json'));

        $this->assertSame('Zeta', $run->wait()->result()->scenario(ClosureScenario::class)->name);
        $this->assertStringContainsString('Zeta', $definition);
        $this->assertStringNotContainsString('ClosureScenario', $definition);

        // A client made now has all three.
        $manager->setMockOutput(self::fixture('receipt.json'));
        $run = $test->cloud(self::KEY)->dispatch();
        $manager->setMockOutput(self::fixture('document-completed-passed.json'));
        $this->expectExceptionObject(new VoltTestException(
            "Tests\Scenarios\ClosureScenario was used for 3 scenarios; pass the name of one: 'Zeta', 'Alpha', 'Extra'."
        ));
        $run->wait()->result()->scenario(ClosureScenario::class);
    }

    /**
     * @return array<string, array{string, int, class-string<RunFailedException|RunStoppedException>}>
     */
    public static function endedRuns(): array
    {
        return [
            'failed' => ['document-failed-no-verdict.json', 2, RunFailedException::class],
            'stopped' => ['document-stopped-by-signal.json', 130, RunStoppedException::class],
        ];
    }

    /**
     * @param class-string<RunFailedException|RunStoppedException> $exception
     */
    #[DataProvider('endedRuns')]
    public function testACloudResultInAnExceptionIsFoundByClass(string $document, int $exitCode, string $exception): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $run = $this->on($manager, VoltTest::create('T')->scenarios([self::scenario('Zeta')]))->cloud(self::KEY)->dispatch();
        $manager->setMockOutput(self::fixture($document));
        $manager->setMockExitCode($exitCode);

        try {
            $run->wait();
            $this->fail('wait() returned');
        } catch (RunFailedException|RunStoppedException $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertSame('Zeta', $e->result()?->scenario(ClosureScenario::class)->name);
        }
    }

    public function testADumpHasNoPathOfAnAnonymousClass(): void
    {
        $scenario = new class () extends BaseScenario {
            protected function settings(ScenarioConfig $c): void
            {
                $c->name('Zeta');
            }
        };
        $manager = $this->engine(self::fixture('receipt.json'));
        $client = $this->on($manager, VoltTest::create('T')->target('https://example.com')->scenarios([$scenario]))->cloud(self::KEY);
        $run = $client->dispatch();
        $manager->setMockOutput(self::fixture('document-completed-passed.json'));
        $this->assertSame('Zeta', $run->wait()->result()->scenario($scenario::class)->name);

        foreach ([$client, $run] as $object) {
            ob_start();
            var_dump($object);
            $dump = ob_get_clean() . print_r($object, true);
            $this->assertStringNotContainsStringIgnoringCase(basename(__FILE__), $dump);
        }
        $this->assertStringContainsString('BaseScenario@anonymous', print_r($run, true));
    }

    private static function scenario(string $name): ClosureScenario
    {
        return new ClosureScenario(static fn (Steps $s) => $s->step('Home')->get('https://example.com/'), $name);
    }
}
