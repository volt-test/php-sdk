<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\Threshold;
use VoltTest\VoltTest;

/**
 * Durations built from whole milliseconds serialize with no fraction, in every definition field
 * that takes one.
 */
class DurationDefinitionJsonTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testConstantLoadDefinitionIsUnchanged(): void
    {
        $test = VoltTest::create('Durations')
            ->load(Load::constant(
                virtualUsers: 5,
                duration: Duration::minutes(5),
                rampUp: Duration::of(seconds: 1, milliseconds: 500),
                stopGrace: Duration::seconds(0),
            ))
            ->http(timeout: Duration::seconds(10), idleTimeout: Duration::of(minutes: 1, seconds: 30))
            ->thresholds([
                Threshold::p95(below: Duration::milliseconds(1500)),
                Threshold::p99(atMost: Duration::seconds(2))->abortOnFail(delay: Duration::seconds(30)),
            ]);
        $test->scenario('Browse')->thinkTime(Duration::seconds(1), Duration::seconds(3))
            ->step('Home')->get('http://127.0.0.1/')
            ->thinkTime(Duration::milliseconds(250))
            ->checkResponseTime(below: Duration::of(seconds: 1, milliseconds: 500))
            ->checkResponseTime(atLeast: Duration::milliseconds(9_223_372_036_854));

        $this->assertSame(<<<'JSON'
            {
                "schema_version": "2.0",
                "name": "Durations",
                "virtual_users": 5,
                "duration": "5m",
                "ramp_up": "1s500ms",
                "stop_grace": "0s",
                "http_timeout": "10s",
                "target": {
                    "idle_timeout": "1m30s"
                },
                "thresholds": [
                    "p95 < 1500ms",
                    {
                        "expr": "p99 <= 2000ms",
                        "abort_on_fail": true,
                        "delay_abort": "30s"
                    },
                    "failed < 1"
                ],
                "scenarios": [
                    {
                        "name": "Browse",
                        "description": "",
                        "think_time": "1s-3s",
                        "steps": [
                            {
                                "name": "Home",
                                "request": {
                                    "method": "GET",
                                    "url": "http://127.0.0.1/"
                                },
                                "checks": [
                                    {
                                        "type": "timing",
                                        "duration": "< 1500ms"
                                    },
                                    {
                                        "type": "timing",
                                        "duration": ">= 9223372036854ms"
                                    }
                                ],
                                "think_time": "250ms"
                            }
                        ]
                    }
                ]
            }
            JSON, $test->toJson());
    }

    public function testStagedLoadDefinitionIsUnchanged(): void
    {
        $test = VoltTest::create('Staged')
            ->load(Load::stages(initialVirtualUsers: 1, rampDownGrace: Duration::seconds(5), stopGrace: Duration::of(hours: 1, milliseconds: 1))
                ->rampTo(10, over: Duration::minutes(1))
                ->hold(Duration::hours(2_562_047)));
        $test->scenario('Browse')->step('Home')->get('http://127.0.0.1/');

        $this->assertSame(<<<'JSON'
            {
                "schema_version": "2.0",
                "name": "Staged",
                "stages": [
                    {
                        "duration": "1m",
                        "target": 10
                    },
                    {
                        "duration": "2562047h",
                        "target": 10
                    }
                ],
                "initial_virtual_users": 1,
                "ramp_down_grace": "5s",
                "stop_grace": "1h1ms",
                "thresholds": [
                    "failed < 1"
                ],
                "scenarios": [
                    {
                        "name": "Browse",
                        "description": "",
                        "steps": [
                            {
                                "name": "Home",
                                "request": {
                                    "method": "GET",
                                    "url": "http://127.0.0.1/"
                                }
                            }
                        ]
                    }
                ]
            }
            JSON, $test->toJson());
    }
}
