<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalServer;
use VoltTest\Engine;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\File;
use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\Result\CheckResult;
use VoltTest\Result\Failure;
use VoltTest\Result\Result;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against the local `php -S` server,
 * which reports what it received: multipart() parts, binaryBody() bytes, and a binary response
 * read with binaryResponse().
 */
#[Group('engine-smoke')]
class EngineMultipartSmokeTest extends TestCase
{
    private LocalServer $server;

    private string $cwd;

    private ?string $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorHandler::register();
        $this->cwd = (string) getcwd();

        $this->server = new LocalServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        if ($this->dir !== null) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->dir);
        }
        $this->server->stop();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testMultipartFieldsAndFilesArriveIntactWithARelativePath(): void
    {
        $name = 'volt-test-upload-' . bin2hex(random_bytes(4)) . '.txt';
        $content = "line one\nline two\x00\xff" . str_repeat('x', 4096);
        $png = "\x89PNG\r\n\x1a\n" . random_bytes(512);
        // The file exists only in the directory PHP runs in, so only a run that reads it from
        // there finds it: the engine inherits PHP's current directory.
        $this->chdirToTempDir();
        $this->assertNotFalse(file_put_contents($name, $content));
        $this->assertFileDoesNotExist($this->cwd . '/' . $name);

        $test = $this->test();
        $test->scenario('Upload')->step('Upload')->post($this->server->url() . '/multipart')->multipart(
            fields: ['title' => 'Quarterly report', 'vu' => '${vu_id}'],
            files: [
                'doc' => File::path($name),
                'avatar' => File::bytes($png, filename: 'avatar-${vu_id}.png', contentType: 'image/png'),
            ],
        )->checkStatus(200);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertStringContainsString('"path": "' . $name . '"', $test->toJson());
        $this->assertPassedWithoutFailedRequests($result);
        $parts = $this->logged('multipart');
        $this->assertNotEmpty($parts, 'No multipart request reached the server');
        foreach ($parts as $part) {
            $this->assertSame(['title' => 'Quarterly report', 'vu' => '1'], $part['fields']);
            $this->assertSame([
                'avatar' => ['filename' => 'avatar-1.png', 'content_type' => 'image/png', 'size' => strlen($png), 'sha256' => hash('sha256', $png)],
                'doc' => ['filename' => $name, 'content_type' => 'application/octet-stream', 'size' => strlen($content), 'sha256' => hash('sha256', $content)],
            ], $part['files']);
        }
    }

    public function testBinaryBodyArrivesByteForByte(): void
    {
        $bytes = "\x00\x01\x02\xfe\xff\r\n" . random_bytes(2048) . '${not_a_reference}';
        $test = $this->test();
        $test->scenario('Bytes')->step('Send')->post($this->server->url() . '/binary-body')
            ->binaryBody($bytes, contentType: 'application/x-volt-test')
            ->checkStatus(200);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertPassedWithoutFailedRequests($result);
        $bodies = $this->logged('binary-body');
        $this->assertNotEmpty($bodies, 'No binary body reached the server');
        foreach ($bodies as $body) {
            $this->assertSame(['content_type' => 'application/x-volt-test', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $body);
        }
    }

    /**
     * The engine takes response_type binary, and body checks read bytes that are not UTF-8. They
     * read raw bytes without binaryResponse() too: what it changes is the debug log.
     */
    public function testBinaryResponseIsTakenAndBodyChecksReadTheBytes(): void
    {
        $test = $this->test();
        $test->scenario('Logo')->step('Logo')->get($this->server->url() . '/binary-response')
            ->binaryResponse()
            ->checkStatus(200)
            ->checkBodyContains('VTBINARY', onFail: OnFail::Fail)
            ->checkBodySize(atLeast: 20, onFail: OnFail::Fail);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertStringContainsString('"response_type": "binary"', $test->toJson());
        $this->assertPassedWithoutFailedRequests($result);
        $bodyChecks = array_values(array_filter($result->checks, static fn (CheckResult $c): bool => $c->type === 'body'));
        $this->assertCount(2, $bodyChecks);
        foreach ($bodyChecks as $check) {
            $this->assertGreaterThan(0, $check->passes, $check->name . ' never passed');
            $this->assertSame(0, $check->fails, $check->name . ' failed');
        }
    }

    public function testCloudDispatchRefusesInlineBytesBeforeAnyRequest(): void
    {
        // phpunit.xml points the cloud at a closed port, so a refusal that names the key came
        // from the engine's own checks, before it sent anything.
        $this->assertSame('http://127.0.0.1:9', getenv('VOLTTEST_CLOUD_BASE_URL'));
        foreach ([
            'request.files.f.content_base64' => static fn (Step $s): Step => $s->multipart(files: ['f' => File::bytes('x')]),
            'request.body_base64' => static fn (Step $s): Step => $s->binaryBody("\x00"),
        ] as $key => $body) {
            $test = VoltTest::create('Cloud bytes')->engine(self::engine());
            $body($test->scenario('S')->step('A')->post('https://example.com/upload'));

            try {
                $test->cloud(apiKey: 'vt_SMOKEKEY1234567890')->dispatch();
                $this->fail('dispatch() took ' . $key);
            } catch (ConfigException $e) {
                $this->assertStringContainsString("scenarios[0].steps[0].{$key}: is not available on VoltTest Cloud yet", $e->getMessage());
            }
        }
    }

    private function test(): VoltTest
    {
        return VoltTest::create('Multipart and binary')->engine(self::engine())->load(Load::constant(virtualUsers: 1, duration: '1s'));
    }

    private function assertPassedWithoutFailedRequests(Result $result): void
    {
        $this->assertTrue($result->passed(), 'Failures: ' . implode('; ', array_map(static fn (Failure $f): string => $f->describe(), $result->failures())));
        $this->assertGreaterThan(0, $result->summary->requests, 'The engine sent no request');
        $this->assertSame(0, $result->summary->failedRequests, 'A request failed');
    }

    /**
     * The JSON the server logged after "$prefix: ", one entry per request.
     *
     * @return list<array<array-key, mixed>>
     */
    private function logged(string $prefix): array
    {
        $log = $this->server->logFile();
        $this->assertNotNull($log);
        $entries = [];
        foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $at = strpos($line, $prefix . ': ');
            if ($at === false) {
                continue;
            }
            $entry = json_decode(substr($line, $at + strlen($prefix) + 2), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($entry);
            $entries[] = $entry;
        }

        return $entries;
    }

    private function chdirToTempDir(): void
    {
        $dir = sys_get_temp_dir() . '/volt-test-smoke-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir));
        $this->dir = (string) realpath($dir);
        $this->assertTrue(chdir($this->dir));
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a CI job without it can't pass.
     */
    private static function engine(): Engine
    {
        $path = dirname(__DIR__) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
        if (! is_file($path)) {
            self::fail("No engine at {$path}: run composer install to download the engine");
        }

        return Engine::at($path);
    }
}
