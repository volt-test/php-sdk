<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\VoltTest;

/**
 * fromJson() and the top-level cookies object; scenario and step cookies pass through as written.
 */
class FromJsonCookiesTest extends TestCase
{
    private const SENTINEL = 'zzSENTINELcookievalue';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testTopLevelCookiesAreReadAndWrittenBack(): void
    {
        $json = self::definition('{"locale":"en-GB","ab":"${variant}","1":"x","empty":""}');

        $test = VoltTest::fromJson($json);
        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['locale' => 'en-GB', 'ab' => '${variant}', '1' => 'x', 'empty' => ''], $array['cookies']);
        $this->assertSame(
            json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testEmptyCookiesObjectIsNotSet(): void
    {
        $array = VoltTest::fromJson(self::definition('{}'))->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertArrayNotHasKey('cookies', $array);
    }

    public function testALaterCookiesCallReplacesTheImportedCookies(): void
    {
        $test = VoltTest::fromJson(self::definition('{"a":"1"}'));

        $this->assertArrayNotHasKey('cookies', $test->cookies([])->toArray());
        $array = $test->cookies(['b' => '2'])->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['b' => '2'], $array['cookies']);
    }

    public function testImportedCookiesReachTheRunPayload(): void
    {
        $test = VoltTest::fromJson(self::definition('{"session":"${env.SID}"}'));
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        $test->run();

        $payload = json_decode($processManager->getWrittenInput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(['session' => '${env.SID}'], $payload['cookies']);
    }

    public function testScenarioAndStepCookiesPassThroughAsWritten(): void
    {
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","scenarios":[{"name":"S",'
            . '"auto_handle_cookies":true,"cookies":{"locale":"de-DE","__Host-cart":""},"steps":['
            . '{"name":"A","cookies":{"session":"${sid}"},"clear_cookies":true,"request":{"method":"GET","url":"https://e.example/"}},'
            . '{"name":"B","cookies":{},"clear_cookies":false,"request":{"method":"GET","url":"https://e.example/b"}}]}]}';

        $test = VoltTest::fromJson($json);

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertSame(
            json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedCookies(): array
    {
        return [
            'null' => ['null', 'fromJson(): cookies must be an object of cookie names to values, got null'],
            'a list' => ['["a"]', 'fromJson(): cookies must be an object of cookie names to values, got array'],
            'an empty list' => ['[]', 'fromJson(): cookies must be an object of cookie names to values, got array'],
            'a string' => ['"a=1"', 'fromJson(): cookies must be an object of cookie names to values, got string'],
            'a number' => ['1', 'fromJson(): cookies must be an object of cookie names to values, got int'],
            'a null value' => ['{"a":null}', "fromJson(): cookies value of 'a' must be a string, got null"],
            'a number value' => ['{"a":1}', "fromJson(): cookies value of 'a' must be a string, got int"],
            'a bool value' => ['{"a":true}', "fromJson(): cookies value of 'a' must be a string, got bool"],
            'an object value' => ['{"a":{}}', "fromJson(): cookies value of 'a' must be a string, got stdClass"],
            'a list value' => ['{"a":["x"]}', "fromJson(): cookies value of 'a' must be a string, got array"],
            'a space in a name' => ['{"a b":"x"}', 'fromJson(): cookies name "a b" is not a cookie name'],
            'an empty name' => ['{"":"x"}', 'fromJson(): cookies name "" is not a cookie name'],
            'a LF in a value' => ['{"a":"x\ny"}', "fromJson(): cookies value of 'a' must not contain a line break (CR or LF) or NUL"],
            'a NUL in a value' => ['{"a":"x\u0000y"}', "fromJson(): cookies value of 'a' must not contain a line break (CR or LF) or NUL"],
        ];
    }

    #[DataProvider('refusedCookies')]
    public function testBadCookiesAreRefused(string $cookies, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        VoltTest::fromJson(self::definition($cookies));
    }

    public function testRepeatedTopLevelCookiesAreRefused(): void
    {
        // The definition format merges the two objects key by key; json_decode() keeps only the last.
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","cookies":{"a":"1"},"cookies":{"b":"2"},'
            . '"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the top-level key 'cookies' appears more than once; keep one cookies object");

        VoltTest::fromJson($json);
    }

    public function testRepeatedEscapedTopLevelCookiesAreRefused(): void
    {
        // "c\u006fokies" is "cookies" once decoded.
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","cookies":{"a":"1"},"c\\u006fokies":{}}';

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the top-level key 'cookies' appears more than once");

        VoltTest::fromJson($json);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function caseVariants(): array
    {
        return ['Cookies' => ['Cookies'], 'COOKIES' => ['COOKIES'], 'cooKies' => ['cooKies']];
    }

    #[DataProvider('caseVariants')]
    public function testACaseVariantIsRefusedAsAnUnsupportedKey(string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson() does not support the top-level key '{$key}' yet");

        VoltTest::fromJson(self::definition('{"a":"1"}', key: $key));
    }

    public function testACaseVariantBesideCookiesIsRefused(): void
    {
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","cookies":{"a":"1"},"Cookies":{"a":"2"},'
            . '"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson() does not support the top-level key 'Cookies' yet");

        VoltTest::fromJson($json);
    }

    public function testCookiesKeysInsideAStepAreNotARepeatedTopLevelCookies(): void
    {
        $step = '{"name":"A","cookies":{"x":"1"},"request":{"method":"POST","url":"https://e.example/","body_type":"json",'
            . '"body_json":{"cookies":{"x":1},"cookies":{"y":2}}}}';
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","cookies":{"a":"1"},'
            . '"scenarios":[{"name":"S","cookies":{"s":"1"},"steps":[' . $step . ']}]}';

        $array = VoltTest::fromJson($json)->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['a' => '1'], $array['cookies']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function valuesNotEchoed(): array
    {
        return [
            'a LF' => ['{"session":"' . self::SENTINEL . '\n"}'],
            'a CR' => ['{"session":"\r' . self::SENTINEL . '"}'],
            'a NUL' => ['{"session":"' . self::SENTINEL . '\u0000"}'],
            'a non-string value' => ['{"session":["' . self::SENTINEL . '"]}'],
            'a bad name after it' => ['{"session":"' . self::SENTINEL . '","a b":"' . self::SENTINEL . '"}'],
            'cookies itself' => ['"' . self::SENTINEL . '"'],
        ];
    }

    #[DataProvider('valuesNotEchoed')]
    public function testMessagesAndTracesNeverHoldACookieValue(string $cookies): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            VoltTest::fromJson(self::definition($cookies));
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('cookies', $e->getMessage());
            $arguments = '';
            for ($error = $e; $error !== null; $error = $error->getPrevious()) {
                $this->assertStringNotContainsString(self::SENTINEL, $error->getMessage() . $error->getTraceAsString());
                foreach ($error->getTrace() as $frame) {
                    if (! str_starts_with($frame['class'] ?? '', 'Tests\\') && ! str_starts_with($frame['class'] ?? '', 'PHPUnit\\')) {
                        $arguments .= print_r($frame['args'] ?? [], true);
                    }
                }
            }
            $this->assertStringNotContainsString(self::SENTINEL, $arguments);
            $this->assertStringContainsString('SensitiveParameterValue', $arguments, 'The trace has no arguments to check');
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherKeyErrors(): array
    {
        return [
            'description' => ['"description":1'],
            'duration' => ['"duration":5'],
            'http_timeout' => ['"http_timeout":true'],
        ];
    }

    /**
     * The helpers that read the other top-level keys get them without the cookies, so a refusal
     * there never has a cookie value in its trace.
     */
    #[DataProvider('otherKeyErrors')]
    public function testAnotherKeysRefusalNeverHoldsTheCookiesInItsTrace(string $member): void
    {
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"cookies":{"session":"' . self::SENTINEL . '"},' . $member
            . ',"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            VoltTest::fromJson($json);
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $arguments = '';
            foreach ($e->getTrace() as $frame) {
                if (! str_starts_with($frame['class'] ?? '', 'Tests\\') && ! str_starts_with($frame['class'] ?? '', 'PHPUnit\\')) {
                    $arguments .= print_r($frame['args'] ?? [], true);
                }
            }
            $this->assertStringNotContainsString(self::SENTINEL, $e->getMessage() . $arguments);
            $this->assertStringContainsString('SensitiveParameterValue', $arguments, 'The trace has no arguments to check');
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    /**
     * A definition text with $cookies, written as given, under the top-level $key.
     */
    private static function definition(string $cookies, string $key = 'cookies'): string
    {
        return '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","' . $key . '":' . $cookies
            . ',"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';
    }
}
