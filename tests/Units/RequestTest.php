<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\InvalidRequestValidationException;
use VoltTest\Request;

class RequestTest extends TestCase
{
    private Request $request;

    protected function setUp(): void
    {
        $this->request = new Request('Login');
    }

    public function testRequestIsFinalAndInternal(): void
    {
        $class = new \ReflectionClass(Request::class);

        $this->assertTrue($class->isFinal());
        $this->assertStringContainsString('@internal', (string) $class->getDocComment());
    }

    public function testKeyOrder(): void
    {
        $this->request->setRawBody('x', 'text/plain')->setMethod('POST', 'https://example.com')->addHeader('Accept', '*/*');

        $this->assertSame(['method', 'url', 'headers', 'body_type', 'body'], array_keys($this->request->toArray()));
    }

    public function testWithoutAVerbToArrayNamesTheStep(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Login': no request: call get(), post() or another verb with the URL");

        $this->request->toArray();
    }

    public function testWithoutAVerbABodyIsAccepted(): void
    {
        $this->request->setJsonBody(['a' => 1]);

        $this->assertSame(
            ['method' => 'PUT', 'url' => '/a', 'body_type' => 'json', 'body_json' => ['a' => 1]],
            $this->request->setMethod('PUT', '/a')->toArray()
        );
    }

    #[DataProvider('validMethodProvider')]
    public function testValidMethods(string $method): void
    {
        $this->request->setMethod($method, 'https://example.com');
        $this->assertSame(strtoupper($method), $this->request->toArray()['method']);
    }

    /**
     * @return list<array{string}>
     */
    public static function validMethodProvider(): array
    {
        return [['GET'], ['POST'], ['PUT'], ['DELETE'], ['PATCH'], ['HEAD'], ['OPTIONS'], ['get'], ['Post']];
    }

    public function testInvalidMethod(): void
    {
        $this->expectException(InvalidRequestValidationException::class);
        $this->request->setMethod('INVALID', 'https://example.com');
    }

    public function testRefusedVerbKeepsTheEarlierRequest(): void
    {
        $this->request->setMethod('POST', 'https://example.com/a')->setJsonBody(['a' => 1]);

        try {
            $this->request->setMethod('GET', 'https://example.com/b');
            $this->fail('get() after a body was accepted');
        } catch (InvalidRequestValidationException) {
        }

        $this->assertSame('POST', $this->request->toArray()['method']);
        $this->assertSame('https://example.com/a', $this->request->toArray()['url']);
    }

    #[DataProvider('validHeaderProvider')]
    public function testValidHeaders(string $name, string $value): void
    {
        $this->request->setMethod('GET', 'https://example.com')->addHeader($name, $value);
        $headers = (array) $this->request->toArray()['headers'];
        $this->assertSame([$name => $value], $headers);
    }

    /**
     * @return list<array{string, string}>
     */
    public static function validHeaderProvider(): array
    {
        return [
            ['Content-Type', 'application/json'],
            ['Authorization', 'Bearer token123'],
            ['X-Custom-Header', 'custom-value'],
            ['Accept', '*/*'],
            ['User-Agent', 'PHPUnit Test'],
        ];
    }

    #[DataProvider('invalidHeaderProvider')]
    public function testInvalidHeaders(string $name, string $value): void
    {
        $this->expectException(InvalidRequestValidationException::class);
        $this->expectExceptionMessage("step 'Login': ");
        $this->request->addHeader($name, $value);
    }

    /**
     * @return list<array{string, string}>
     */
    public static function invalidHeaderProvider(): array
    {
        return [
            ['', 'value'],
            ['Invalid Header', 'value'],
            ['Content-Type', "value\r\nInjection"],
            ['X-A', "value\nInjection"],
            ['Header@Invalid', 'value'],
            ['(Invalid)', 'value'],
        ];
    }
}
