<?php

namespace Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LocalApiUrlTest extends TestCase
{
    /**
     * @return array<string, array{string|false|null, string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'unset' => [false, 'not set'],
            'null' => [null, 'not set'],
            'empty' => ['', 'not set'],
            'https fly.dev host' => ['https://some-api.fly.dev', 'hosted VoltTest domain (fly.dev)'],
            'any fly.dev host' => ['http://anything.fly.dev', 'hosted VoltTest domain (fly.dev)'],
            'fly.dev in the path' => ['http://localhost:8081/x.fly.dev', 'hosted VoltTest domain (fly.dev)'],
            'volt-test.com' => ['https://api.volt-test.com', 'hosted VoltTest domain (volt-test.com)'],
            'volt-test.com in capitals' => ['http://API.VOLT-TEST.COM', 'hosted VoltTest domain (volt-test.com)'],
            'longer host' => ['http://localhost.evil.example', 'host must be localhost or 127.0.0.1'],
            'longer IP host' => ['http://127.0.0.1.nip.io:8081', 'host must be localhost or 127.0.0.1'],
            'user info' => ['http://user@127.0.0.1:8081', 'no user name or password'],
            'user and password' => ['http://user:secret@localhost:8081', 'no user name or password'],
            'local host as user info' => ['http://127.0.0.1:8081@10.0.0.1', 'no user name or password'],
            'another address' => ['http://10.0.0.1:8081', 'host must be localhost or 127.0.0.1'],
            'IPv6 loopback' => ['http://[::1]:8081', 'host must be localhost or 127.0.0.1'],
            'host in capitals' => ['http://LOCALHOST:8081', 'host must be localhost or 127.0.0.1'],
            'https' => ['https://localhost:8081', 'scheme must be http'],
            'no scheme' => ['localhost:8081', 'scheme must be http'],
            'path' => ['http://localhost:8081/api/v1', 'no path, query or fragment'],
            'query' => ['http://localhost:8081?x=1', 'no path, query or fragment'],
            'fragment' => ['http://localhost:8081#x', 'no path, query or fragment'],
            'port out of range' => ['http://localhost:99999', 'not a URL'],
            'port zero' => ['http://localhost:0', 'with an optional port'],
            'trailing space' => ['http://localhost:8081 ', 'with an optional port'],
            'line break' => ["http://localhost:8081\n", 'with an optional port'],
            'two slashes' => ['http://localhost:8081//', 'no path, query or fragment'],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function testRefuses(string|false|null $url, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        LocalApiUrl::check($url);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedUrls(): array
    {
        return [
            'localhost' => ['http://localhost', 'http://localhost'],
            'localhost with a port' => ['http://localhost:8081', 'http://localhost:8081'],
            'loopback with a port and a slash' => ['http://127.0.0.1:8081/', 'http://127.0.0.1:8081'],
            'localhost with a slash' => ['http://localhost/', 'http://localhost'],
        ];
    }

    #[DataProvider('acceptedUrls')]
    public function testAccepts(string $url, string $expected): void
    {
        $this->assertSame($expected, LocalApiUrl::check($url));
    }

    public function testSavedEnvPutsBackSetAndUnsetValues(): void
    {
        $set = 'VOLTTEST_SAVED_ENV_SET_' . bin2hex(random_bytes(4));
        $unset = 'VOLTTEST_SAVED_ENV_UNSET_' . bin2hex(random_bytes(4));
        putenv($set . '=before');
        $env = new SavedEnv();

        try {
            $env->set($set, 'during');
            $env->set($set, 'again');
            $env->set($unset, 'during');
            $this->assertSame('again', getenv($set));
            $this->assertSame('during', getenv($unset));

            $env->restore();

            $this->assertSame('before', getenv($set));
            $this->assertFalse(getenv($unset));
        } finally {
            putenv($set);
            putenv($unset);
        }
    }
}
