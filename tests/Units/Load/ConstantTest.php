<?php

namespace Tests\Units\Load;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Constant;
use VoltTest\Load\Load;

class ConstantTest extends TestCase
{
    public function testOnlyVirtualUsers(): void
    {
        $load = Load::constant(virtualUsers: 100);

        $this->assertInstanceOf(Constant::class, $load);
        $this->assertSame(['virtual_users' => 100], $load->toArray());
        $this->assertNoVusKey($load->toArray());
    }

    public function testAllArguments(): void
    {
        $load = Load::constant(virtualUsers: 100, duration: '5m', rampUp: '30s', stopGrace: '10s');

        $this->assertSame(
            ['virtual_users' => 100, 'duration' => '5m', 'ramp_up' => '30s', 'stop_grace' => '10s'],
            $load->toArray()
        );
        $this->assertNoVusKey($load->toArray());
    }

    public function testZeroRampUpAndStopGraceAreKept(): void
    {
        $load = Load::constant(virtualUsers: 1, rampUp: '0s', stopGrace: '0s');

        $this->assertSame(['virtual_users' => 1, 'ramp_up' => '0s', 'stop_grace' => '0s'], $load->toArray());
    }

    public function testGoDurationFormatIsAccepted(): void
    {
        $load = Load::constant(virtualUsers: 5, duration: '1h30m', rampUp: '1.5m');

        $this->assertSame(['virtual_users' => 5, 'duration' => '1h30m', 'ramp_up' => '1.5m'], $load->toArray());
    }

    public function testDurationObjectsAreEmittedAsGoStrings(): void
    {
        $load = Load::constant(
            virtualUsers: 10,
            duration: Duration::of(hours: 1, minutes: 2),
            rampUp: Duration::milliseconds(1500),
            stopGrace: Duration::of(),
        );

        $this->assertSame(
            ['virtual_users' => 10, 'duration' => '1h2m', 'ramp_up' => '1s500ms', 'stop_grace' => '0s'],
            $load->toArray()
        );
    }

    public function testStringsAreEmittedUnchanged(): void
    {
        $load = Load::constant(virtualUsers: 10, duration: '90s', rampUp: '90s', stopGrace: '90s');

        $this->assertSame(
            ['virtual_users' => 10, 'duration' => '90s', 'ramp_up' => '90s', 'stop_grace' => '90s'],
            $load->toArray()
        );
    }

    public function testZeroDurationObjectFailsExactlyLikeTheZeroString(): void
    {
        $this->assertSame(
            $this->messageOf(static fn () => Load::constant(1, duration: '0s')),
            $this->messageOf(static fn () => Load::constant(1, duration: Duration::seconds(0)))
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidVirtualUsersProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
        ];
    }

    #[DataProvider('invalidVirtualUsersProvider')]
    public function testInvalidVirtualUsersThrows(int $virtualUsers): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(
            sprintf('Load::constant() virtualUsers must be at least 1, got %d', $virtualUsers)
        );

        Load::constant(virtualUsers: $virtualUsers);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidDurationProvider(): array
    {
        return [
            'zero' => ['0s'],
            'negative' => ['-1s'],
            'no unit' => ['5'],
            'unknown unit' => ['5x'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidDurationProvider')]
    public function testInvalidDurationThrows(string $duration): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(sprintf(
            "Load::constant() duration must be a positive duration like '30s' or '5m', got '%s'",
            $duration
        ));

        Load::constant(virtualUsers: 10, duration: $duration);
    }

    public function testNegativeRampUpThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::constant() rampUp must be a duration like '0s', '30s' or '5m', got '-1s'");

        Load::constant(virtualUsers: 10, rampUp: '-1s');
    }

    public function testNegativeStopGraceThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::constant() stopGrace must be a duration like '0s', '30s' or '5m', got '-1s'");

        Load::constant(virtualUsers: 10, stopGrace: '-1s');
    }

    /**
     * @param \Closure(): mixed $call
     */
    private function messageOf(\Closure $call): string
    {
        try {
            $call();
        } catch (VoltTestException $e) {
            return $e->getMessage();
        }
        $this->fail('Expected a VoltTestException');
    }

    /**
     * Fails when any key, at any depth, contains "vus". The SDK uses JSON names, never k6 names.
     *
     * @param array<array-key, mixed> $data
     */
    private function assertNoVusKey(array $data, string $path = ''): void
    {
        foreach ($data as $key => $value) {
            $this->assertStringNotContainsString('vus', (string) $key, "Key {$path}{$key} contains 'vus'");
            if (is_array($value)) {
                $this->assertNoVusKey($value, "{$path}{$key}.");
            }
        }
    }
}
