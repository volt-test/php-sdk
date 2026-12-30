<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChecksTraces;
use VoltTest\Configuration;
use VoltTest\Data\Csv;
use VoltTest\Engine;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\File;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * An address the caller gave can have a password or a token in it, and an exception ends up in the
 * log of a CI run: its message, and the arguments PHP prints in the stack trace.
 */
class AddressInExceptionsTest extends TestCase
{
    use ChecksTraces;

    // Short, so all of it is in the 15 bytes PHP prints of an argument. No step or target() takes it.
    private const ADDRESS = 'b:PW9@h?t=TOK9';

    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];

    /**
     * @return iterable<string, array{\Closure(): mixed, string}>
     */
    public static function calls(): iterable
    {
        $baseUrl = "target.base_url must be an absolute http(s) URL such as 'https://api.example.com' or start with \${...}, got ";
        yield 'target()' => [static fn () => VoltTest::create('T')->target(self::ADDRESS), $baseUrl . "'h?...'"];
        yield 'target() with a wrong port' => [
            static fn () => VoltTest::create('T')->target('http://b:PW9@h:99999'),
            $baseUrl . "'http://h:99999'",
        ];
        yield 'target() with a slash in the password' => [
            static fn () => VoltTest::create('T')->target('http://b:PW9/@h'),
            $baseUrl . "'http://...'; in a password, write \"/\", \"?\" and \"#\" as %2F, %3F and %23",
        ];
        yield 'target() with a query' => [
            static fn () => VoltTest::create('T')->target('http://b:PW9@h/?t=TOK9'),
            "target.base_url must not contain a query string or fragment, got 'http://h/?...'",
        ];
        yield 'target() with a question mark in the password' => [
            static fn () => VoltTest::create('T')->target('http://b:1?PW9@h'),
            "target.base_url must not contain a query string or fragment, got 'http://...'; in a password, write \"/\", \"?\" and \"#\" as %2F, %3F and %23",
        ];
        yield 'restoreBaseUrl()' => [static fn () => (new Configuration('T'))->restoreBaseUrl(self::ADDRESS), $baseUrl . "'h?...'"];
        $step = "step 'Sign in': the URL must be an absolute http(s) URL, start with \${...}, or be a path starting with '/', got ";
        foreach (self::VERBS as $verb) {
            yield "{$verb}()" => [static fn () => (new Step('Sign in'))->{$verb}(self::ADDRESS), $step . "'h?...'"];
        }
        yield 'get() with two slashes' => [
            static fn () => (new Step('Sign in'))->get('//b:PW9@h/x'),
            "step 'Sign in': the URL must not start with '//'; use an absolute URL or a path starting with a single '/', got '//h/x'",
        ];
        yield 'get() with a slash in the password' => [
            static fn () => (new Step('Sign in'))->get('http:/b:PW9/@h/x'),
            $step . "'http:/...'; in a password, write \"/\", \"?\" and \"#\" as %2F, %3F and %23",
        ];
        yield 'get() behind a body' => [
            static fn () => (new Step('Sign in'))->json([])->get('http://b:PW9@h'),
            "step 'Sign in': ",
        ];
        $url = "step 'Sign in': checkFinalUrl() takes an absolute http(s) URL, got ";
        yield 'checkFinalUrl()' => [static fn () => (new Step('Sign in'))->checkFinalUrl(self::ADDRESS), $url . '"h?..."'];
        yield 'checkFinalUrl() with a wrong port' => [
            static fn () => (new Step('Sign in'))->checkFinalUrl('http://b:PW9@h:99x/?t=TOK9'),
            $url . '"http://h:99x/?..."; the port must be digits',
        ];
        yield 'checkFinalUrl() with a slash in the password' => [
            static fn () => (new Step('Sign in'))->checkFinalUrl('http://b:PW9/@h/'),
            $url . '"http://..."; in a password, write "/", "?" and "#" as %2F, %3F and %23',
        ];
        yield 'checkFinalUrl() with a path' => [
            static fn () => (new Step('Sign in'))->checkFinalUrl('/pay?PW9'),
            $url . '"/pay?..."; to check part of the URL, use checkFinalUrlContains()',
        ];
        yield 'checkFinalUrl() with a variable' => [
            static fn () => (new Step('Sign in'))->checkFinalUrl('${B}/pay?PW9'),
            '; to check the path, use checkFinalUrlContains() with it',
        ];
        yield 'checkFinalUrl() that is not UTF-8' => [
            static fn () => (new Step('Sign in'))->checkFinalUrl("PW9\xff"),
            "step 'Sign in': checkFinalUrl() url must be valid UTF-8",
        ];
        yield 'checkFinalUrlContains() that is not UTF-8' => [
            static fn () => (new Step('Sign in'))->checkFinalUrlContains("PW9\xff"),
            "step 'Sign in': checkFinalUrlContains() text must be valid UTF-8",
        ];
        $label = "(): the label \"url %s \\\"http://h/?...\\\"\" is already used by checks[0]; set a name: that is unique in the step";
        foreach (['checkFinalUrl' => 'equals', 'checkFinalUrlContains' => 'contains', 'checkFinalUrlMatches' => 'matches'] as $method => $operator) {
            yield "{$method}() twice" => [
                static fn () => (new Step('Sign in'))->{$method}('http://b:PW9@h/?t=TOK9')->{$method}('http://b:PW9@h/?t=TOK9'),
                "step 'Sign in': {$method}" . sprintf($label, $operator),
            ];
        }
        foreach (['checkFinalUrlContains' => 'contains', 'checkFinalUrlMatches' => 'matches'] as $method => $operator) {
            yield "{$method}() with a token in front of the address" => [
                static fn () => (new Step('Sign in'))->{$method}('/cb?t=TOK9&next=http://a.test/PW9')->{$method}('/cb?t=TOK9&next=http://a.test/PW9'),
                "the label \"url {$operator} \\\"/cb?...\\\"\" is already used",
            ];
        }
        yield 'a label cut in the password' => [
            static fn () => (new Step('Sign in'))
                ->checkFinalUrl('http://b:' . str_repeat('PW9', 50) . '@h/')
                ->checkFinalUrl('http://b:' . str_repeat('PW9', 50) . '@h/x'),
            'the label "url equals \"http://..." is already used',
        ];
        yield 'a data file' => [
            static fn () => self::testWithData('https://b:PW9@h/users.csv?t=TOK9')->run(),
            "scenario 'Load': data_config.data_source file not found: 'https://h/users.csv?...'",
        ];
        yield 'a data file of a definition' => [
            static fn () => VoltTest::fromJson((string) json_encode([
                'schema_version' => '2.0', 'name' => 'T', 'virtual_users' => 1, 'duration' => '1s',
                'scenarios' => [['name' => 'Load', 'data_config' => ['data_source' => 'https://b:PW9@h/users.csv?t=TOK9', 'mode' => 'random'], 'steps' => []]],
            ]))->engine(Engine::at('/no/such/engine'))->run(),
            "scenario 'Load': data_config.data_source file not found: 'https://h/users.csv?...'; a relative path",
        ];
        yield 'an uploaded file' => [
            static fn () => self::testWithUpload('https://b:PW9@h/a.png?t=TOK9')->run(),
            "scenario 'Load', step 'Upload': multipart file 'f' not found: 'https://h/a.png?...'; a relative path",
        ];
        yield 'a path without target()' => [static fn () => self::testWithStep('/pay?t=PW9')->toJson(), "the URL '/pay?...' is a path, so set the base URL"];
    }

    /**
     * @param \Closure(): mixed $call
     */
    #[DataProvider('calls')]
    public function testShowsTheAddressWithoutItsSecrets(\Closure $call, string $message): void
    {
        $thrown = $this->assertThrowsWithoutShowing('PW9', $call);

        $this->assertStringContainsString($message, $thrown->getMessage());
        $this->assertStringNotContainsString('TOK9', $thrown->getMessage());
        $this->assertPrintedWithoutSecrets($call);
    }

    public function testFromJsonShowsTheBaseUrlWithoutItsSecrets(): void
    {
        foreach (['http://b:PW9@h:99999' => 'http://h:99999', self::ADDRESS => 'h?...', 'http://h/?t=TOK9' => 'http://h/?...'] as $address => $shown) {
            $json = (string) json_encode(['schema_version' => '2.0', 'name' => 'T', 'target' => ['base_url' => $address], 'scenarios' => []]);
            $printed = $this->assertPrintedWithoutSecrets(static fn () => VoltTest::fromJson($json));

            $this->assertStringContainsString("got '{$shown}'", $printed);
        }
    }

    public function testFromJsonShowsAWrongValueWithoutTheSecretsOfAnAddress(): void
    {
        $values = [
            'http://b:PW9@h:99999/?t=TOK9' => 'http://h:99999/?...', 'http://b:PW9/@h' => 'http://...', 'b:PW9@h/x' => 'h/x',
            '//b:PW9@h/x' => '//h/x', 'http:/b:PW9@h' => 'http:/h', 'http:b:PW9@h' => 'http:h', 'https//b:PW9@h/x' => 'https//h/x',
            '${env.X}:PW9@h' => 'h', ' b:P W9@h' => 'h', 'https:PW9/x@h' => 'https:...', 'https.//b:PW9@h' => '...', '//PW9@h/x' => '//h/x', "see\nhttp://b:PW9@h" => "see\nhttp://h",
            // Not an address: these stay as they are.
            '1.0' => '1.0', 'a?b#c' => 'a?b#c', 'me@example.com' => 'me@example.com', 'Contact: me@example.com' => 'Contact: me@example.com',
            'http' => 'http', 'a/b@c' => 'a/b@c', '12:30' => '12:30', "it's" => "it's", '/x?y' => '/x?y', 'a:b?c@' => 'a:b?c@',
        ];
        foreach ($values as $value => $shown) {
            $shown = var_export($shown, true);
            // The values are not arguments of a test method, because the printed trace has those too.
            foreach ([
                'schema_version' => 'fromJson(): schema_version must be the string "2.0", got ',
                'http_debug' => 'fromJson(): http_debug must be true or false, got ',
                'expected_statuses' => 'fromJson(): expected_statuses must be a list of status codes, got ',
                'target' => 'fromJson(): target must be an object, got ',
                'scenarios' => 'fromJson(): scenarios must be a list, got ',
                'thresholds' => 'fromJson(): thresholds must be a list of strings and threshold objects, got ',
            ] as $key => $message) {
                $json = (string) json_encode([$key => $value] + ['schema_version' => '2.0', 'name' => 'T']);
                $printed = $this->assertPrintedWithoutSecrets(static fn () => VoltTest::fromJson($json));

                $this->assertStringContainsString($message . $shown, $printed);
            }
        }
    }

    public function testFromJsonShowsNoAddressGivenInsteadOfAnObject(): void
    {
        $stages = ['type' => 'ramping_rate', 'preallocated_virtual_users' => 1, 'stages' => [self::ADDRESS]];
        foreach ([
            'http must be an object, got string' => ['http' => self::ADDRESS],
            'load must be an object, got string' => ['load' => self::ADDRESS],
            'load.stages[0] must be an object, got string' => ['load' => $stages],
            "stages[0] must be an object, got 'h?...'" => ['stages' => [self::ADDRESS]],
            "scenarios[0] must be an object, got 'h?...'" => ['scenarios' => [self::ADDRESS]],
            'scenarios[0].load.stages[0] must be an object, got string' => ['scenarios' => [['name' => 'S', 'load' => $stages]]],
        ] as $message => $definition) {
            $json = (string) json_encode($definition + ['schema_version' => '2.0', 'name' => 'T']);
            $printed = $this->assertPrintedWithoutSecrets(static fn () => VoltTest::fromJson($json));

            $this->assertStringContainsString('fromJson(): ' . $message, $printed);
        }
    }

    public function testFromJsonKeepsTheAddressOutOfTheTraceOfAnotherMistake(): void
    {
        $address = 'https://bob:PW9@shop.test';
        $steps = [['name' => 'L', 'request' => ['method' => 'GET', 'url' => $address . '/x']]];
        $rate = ['type' => 'rate', 'rate' => 5, 'duration' => '1s', 'preallocated_virtual_users' => 1];
        foreach ([
            'name must be' => ['name' => null],
            'description must be' => ['description' => 5],
            "the load key 'zz'" => ['load' => ['zz' => 1]],
            'stop_grace must be' => ['load' => $rate, 'stop_grace' => 5],
            "the http key 'zz'" => ['http' => ['zz' => 1]],
            'max_redirects must be' => ['http' => ['max_redirects' => 'many']],
            'target.idle_timeout must be' => ['target' => ['url' => $address, 'idle_timeout' => 5]],
            'scenarios[0].start_at must be' => ['scenarios' => [['name' => 'S', 'steps' => $steps, 'start_at' => 5]]],
            'scenarios[0].description must not be null' => ['scenarios' => [['name' => 'S', 'steps' => $steps, 'description' => null]]],
        ] as $message => $mistake) {
            $json = (string) json_encode($mistake + ['schema_version' => '2.0', 'name' => 'T', 'target' => ['base_url' => $address]]);
            $thrown = $this->assertThrowsWithoutShowing('PW9', static fn () => VoltTest::fromJson($json));

            $this->assertStringContainsString($message, $thrown->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}> A check, and what it takes in front of the value.
     */
    public static function checks(): iterable
    {
        foreach (['checkHeader', 'checkHeaderContains', 'checkHeaderMatches'] as $check) {
            yield $check => [$check, ['Location']];
        }
        foreach (['checkBodyEquals', 'checkBodyContains', 'checkBodyNotContains', 'checkBodyMatches'] as $check) {
            yield $check => [$check, []];
        }
        foreach (['checkJson', 'checkJsonContains', 'checkJsonMatches', 'checkHtmlText'] as $check) {
            yield $check => [$check, ['a']];
        }
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('checks')]
    public function testCheckShowsNoSecretOfAnAddress(string $check, array $arguments): void
    {
        $address = 'http://b:PW9@h/?t=TOK9';
        foreach ([
            'is already used by checks[0]' => static fn () => (new Step('S'))->{$check}(...$arguments, ...[$address])->{$check}(...$arguments, ...[$address]),
            'must be valid UTF-8' => static fn () => (new Step('S'))->{$check}(...$arguments, ...[$address . "\xff"]),
        ] as $message => $call) {
            $this->assertStringContainsString($message, $this->assertThrowsWithoutShowing('PW9', $call)->getMessage());
            $this->assertPrintedWithoutSecrets($call);
        }
    }

    private static function testWithStep(string $url): VoltTest
    {
        $test = VoltTest::create('T');
        $test->scenario('Pay')->step('Sign in')->get($url);

        return $test;
    }

    private static function testWithData(string $file): VoltTest
    {
        $test = VoltTest::create('T')->engine(Engine::at('/no/such/engine'));
        $test->scenario('Load')->data(Csv::file($file))->step('Home')->get('http://h/');

        return $test;
    }

    private static function testWithUpload(string $file): VoltTest
    {
        $test = VoltTest::create('T')->engine(Engine::at('/no/such/engine'));
        $test->scenario('Load')->step('Upload')->post('http://h/')->multipart(files: ['f' => File::path($file)]);

        return $test;
    }

    /**
     * What PHP prints for an exception nobody catches, with the arguments cut like by default and whole.
     *
     * @param \Closure(): mixed $call
     */
    private function assertPrintedWithoutSecrets(\Closure $call): string
    {
        $printed = '';
        $ignore = ini_set('zend.exception_ignore_args', '0');
        $length = ini_get('zend.exception_string_param_max_len');

        try {
            foreach (['15', '1000000'] as $bytes) {
                ini_set('zend.exception_string_param_max_len', $bytes);

                try {
                    $call();
                    $this->fail('Nothing was thrown');
                } catch (VoltTestException $e) {
                    $printed = (string) $e;
                }
                $this->assertDoesNotMatchRegularExpression('/PW9|TOK9/', $printed);
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignore);
            ini_set('zend.exception_string_param_max_len', (string) $length);
        }

        return $printed;
    }
}
