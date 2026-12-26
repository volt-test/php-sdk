<?php

namespace Tests\Units\Cloud;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudEngine;
use VoltTest\Cloud\CloudReceipt;
use VoltTest\Cloud\CloudRun;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Platform;
use VoltTest\ProcessManager;
use VoltTest\VoltTest;

/**
 * A test and a cloud run on the fake engine, and the recorded cloud output.
 */
abstract class CloudTestCase extends TestCase
{
    protected const KEY = 'vt_SENTINELKEY123456';

    protected const RUN_ID = '7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f';

    protected const TEST_ID = '0c9e8d7f-6a5b-4c3d-8e2f-9a8b7c6d5e4f';

    protected const DASHBOARD_URL = 'https://volt-test.com/runs/' . self::RUN_ID;

    protected const FIXTURES = __DIR__ . '/../files/cloud/';

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        ErrorHandler::unregister();
        parent::tearDown();
    }

    protected function setEnv(string $name, string $value): void
    {
        $this->savedEnv[$name] ??= getenv($name);
        putenv($name . '=' . $value);
    }

    protected static function fixture(string $file): string
    {
        $content = file_get_contents(self::FIXTURES . $file);
        self::assertNotFalse($content);

        return $content;
    }

    /**
     * The end of every UnsupportedByEngineException message. The version is read from the constant,
     * not through the accessor the message uses.
     */
    protected static function oldestVersion(): string
    {
        $pin = (new \ReflectionClassConstant(Platform::class, 'ENGINE_CURRENT_VERSION'))->getValue();
        self::assertIsString($pin);

        return ' The oldest engine version that works is ' . $pin . '.';
    }

    /**
     * An engine with the cloud modes that writes $stdout and exits with $exit.
     */
    protected function engine(string $stdout, int $exit = 0, string $stderr = ''): TestableProcessManager
    {
        $manager = new TestableProcessManager('/opt/volt-test');
        $manager->setMockEngineVersion(0, '{"engine_version":"9.9.9","protocol_version":3,"supported_schema_versions":["1","2.0"]}');
        $manager->setMockOutput($stdout);
        $manager->setMockExitCode($exit);
        $manager->setMockStderr($stderr);

        return $manager;
    }

    protected function test(TestableProcessManager $manager): VoltTest
    {
        $test = VoltTest::create('Checkout');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        return $this->on($manager, $test);
    }

    protected function on(TestableProcessManager $manager, VoltTest $test): VoltTest
    {
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

        return $test;
    }

    protected function cloudRun(TestableProcessManager $manager): CloudRun
    {
        return new CloudRun(
            new CloudEngine(static fn (): ProcessManager => $manager),
            new CloudReceipt(self::RUN_ID, self::TEST_ID, self::DASHBOARD_URL),
            '{"schema_version":"2.0"}',
            ['VOLTTEST_API_KEY' => self::KEY, 'VOLT_TEST_ENV_TOKEN' => 'SENTINELENV']
        );
    }
}
