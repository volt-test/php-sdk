<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Address;
use VoltTest\VoltTest;

/**
 * The rule for one address is tested in Result\ResultTextTest, with the text run() prints.
 */
class AddressTest extends TestCase
{
    private const ADVICE = '; in a password, write "/", "?" and "#" as %2F, %3F and %23';

    /**
     * @return array<string, array{string, string}>
     */
    public static function addresses(): array
    {
        return [
            'a wrong port' => ['http://bob:PW9@host:99999', 'http://host:99999'],
            'upper case' => ['HTTP://bob:PW9@host', 'HTTP://host'],
            'no scheme' => ['bob:PW9@host/x', 'host/x'],
            'only two slashes' => ['//bob:PW9@host/x', '//host/x'],
            'one slash' => ['http:/bob:PW9@host/x', 'http:/host/x'],
            'no slash' => ['http:bob:PW9@h', 'http:h'],
            'upper case and no slash' => ['HTTPS:bob:PW9@h/x', 'HTTPS:h/x'],
            'no colon' => ['https//bob:PW9@host/x', 'https//host/x'],
            'a semicolon' => ['http;//bob:PW9@host/x', 'http;//host/x'],
            'a space in front' => [' http:/bob:PW9@host/x', ' http:/host/x'],
            'another scheme' => ['ftp://bob:PW9@host/x', 'ftp://host/x'],
            'a variable in front' => ['${env.X}:PW9@host/x', 'host/x'],
            'variables' => ['http://bob:${env.PASS}@${env.HOST}:${env.PORT}/${id}?t=TOK9', 'http://${env.HOST}:${env.PORT}/${id}?...'],
            'a query' => ['https://api.example.com/?token=TOK9', 'https://api.example.com/?...'],
            'a fragment' => ['https://api.example.com/x#TOK9', 'https://api.example.com/x#...'],
            'a path' => ['/login?token=TOK9', '/login?...'],
            'a path behind a variable' => ['${env.BASE}/login?token=TOK9', '${env.BASE}/login?...'],
            'a password in front' => ['-u bob:PW9 http://host/x', '...://host/x'],
            'a token in front' => ['host/cb?token=TOK9&next=http://bob:PW9@a.test/', '...://a.test/'],
            'a fragment in front' => ['#TOK9 http://host', '...://host'],
            'a user in front' => ['PW9@host http://a.test/', '...://a.test/'],
            'a password with "://" and a slash' => ['bob:PW9://PW9/PW9@host/x', '...://...'],
            'an address in a path' => ['/go/http://bob:PW9@host/x', '/go/http://host/x'],
        ];
    }

    #[DataProvider('addresses')]
    public function testShowsWhichAddressItIs(string $address, string $shown): void
    {
        $this->assertSame($shown, Address::shown($address));
        $this->assertSame('', Address::advice($address));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unclearAddresses(): iterable
    {
        // Behind each of these stands bob:PW9<character>PW9@host/x.
        foreach (['http://', 'https:///', '//', 'http:/', 'https//', 'http:', 'htp:/', 'ftp://'] as $start) {
            foreach (['/', '?', '#'] as $character) {
                yield "{$start} and {$character}" => [$start . "bob:PW9{$character}PW9@host/x", $start . '...'];
            }
        }
        yield 'a space in front' => [' https//bob:PW9?PW9@host/x', ' https//...'];
        yield 'nothing in front' => ['bob:PW9/PW9@host/x', '...'];
        yield 'a user named like the scheme' => ['https:PW9/PW9@host/x', 'https:...'];
        yield 'the same and a question mark' => ['https:PW9?PW9@host/x', 'https:...'];
        yield 'a start nobody knows' => ['https.//PW9@host/x', '...'];
        yield 'the same and a password' => ['https.//bob:PW9a?PW9@host/x', '...'];
    }

    #[DataProvider('unclearAddresses')]
    public function testHidesTheAddressWhenThePasswordHasNoClearEnd(string $address, string $shown): void
    {
        $this->assertSame($shown, Address::shown($address));
        $this->assertSame(self::ADVICE, Address::advice($address));
    }

    public function testAdviceIsRight(): void
    {
        $test = VoltTest::create('T')->target('http://bob:PW%2F9%3F9%23@host');

        $this->assertSame('http://bob:PW%2F9%3F9%23@host', self::baseUrl($test));
    }

    public function testAddressWithoutASecretStays(): void
    {
        foreach (['', 'x', 'https://', 'http://...', 'https://api.example.com/${id}/x', 'localhost:8080/x', 'example.com/login', 'example.com/@me', 'example.com/a//b', '//cdn.test/@me', 'GET http://host/x', 'url=http://host/x', 'http://[::1]:80/x'] as $address) {
            $this->assertSame($address, Address::shown($address));
            $this->assertSame('', Address::advice($address));
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function texts(): array
    {
        return [
            'no address' => ['the "file" was not found: a/b?c#d@e', 'the "file" was not found: a/b?c#d@e'],
            'in quotes' => ['got "http://bob:PW9@h/x?t=TOK9" and "x"; go on?', 'got "http://h/x?..." and "x"; go on?'],
            'two in quotes' => ['"http://bob:PW9@h/x", "https://bob:PW9@i/"', '"http://h/x", "https://i/"'],
            'an escaped quote in quotes' => ['"http://bob:P\"W9@h/x" and more', '"http://h/x" and more'],
            'three slashes' => ['"http:///bob:PW9?PW9@h/x" and more', '"http:///..." and more'],
            'not in quotes' => ['the "x" at http://bob:PW9@h/x "PW9"?t=TOK9', 'the "x" at http://h/x "PW9"?...'],
            'a quote without an end' => ['url equals "http://bob:PPPP', 'url equals "http://...'],
            'an inner quote without an end' => ['the label "url equals \"http://bob:PPPP..." is used', 'the label "url equals \"http://..." is used'],
            'behind a token' => ['"/cb?token=TOK9&next=http://a.test/" and more', '"/cb?..." and more'],
            'behind a user' => ['"PW9@h/go/http://a.test/" and more', '"...://..." and more'],
            'behind a password in an inner quote' => ['"url contains \"bob:PW9@h/?next=http://a.test/\"" is used', '"url contains \"...://..." is used'],
            'behind a token in an inner quote' => ['"url contains \"/cb?token=TOK9&next=http://a.test/\"" is used', '"url contains \"/cb?..." is used'],
            'behind a token in a quote without an end' => ['url contains "/cb#token=TOK9&next=http://bob:PPPP', 'url contains "/cb#...'],
            'behind a password in a quote without an end' => ['url contains "bob:PW9@h/?next=http://bob:PPPP', 'url contains "...://...'],
            'behind a token and not in quotes' => ['not found: /cb?token=TOK9&next=http://a.test/', 'not found: /cb?...'],
            'a password with "://"' => ['got "htp:/bob:PW9://PW9@h/x" and more', 'got "...://..." and more'],
            'behind a sentence' => ['Is "x" up? Ask me@a.test: http://bob:PW9@h/x', 'Is "x" up? Ask me@a.test: http://h/x'],
            'an inner quote with an end' => ['the label "url equals \"http://bob:PW9@h/x\"" is used', 'the label "url equals \"http://h/x\"" is used'],
        ];
    }

    #[DataProvider('texts')]
    public function testCleansTheAddressesInAText(string $text, string $clean): void
    {
        $this->assertSame($clean, Address::inText($text));
    }

    public function testLongTextWithAQuoteThatHasNoEndIsFast(): void
    {
        $start = hrtime(true);

        $clean = Address::inText('"' . str_repeat('\"', 32768) . ' http://bob:PW9@h/x');

        $this->assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        $this->assertSame('"' . str_repeat('\"', 32768) . ' http://...', $clean);
    }

    private static function baseUrl(VoltTest $test): mixed
    {
        $target = $test->toArray()['target'] ?? null;

        return is_array($target) ? $target['base_url'] ?? null : null;
    }
}
