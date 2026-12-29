<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChecksTraces;
use VoltTest\Configuration;
use VoltTest\Exceptions\VoltTestException;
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
