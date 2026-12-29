<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudClient;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\InvalidRequestValidationException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\File;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * Step::multipart() with File, Step::binaryBody(), Step::binaryResponse(), and the missing-file
 * check of run() and cloud().
 */
class MultipartBinaryTest extends TestCase
{
    // Bytes that must never show in a message.
    private const SECRET_BYTES = "zzSENTINELbytes\x00\xff";

    private ?string $cwd = null;

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->cwd !== null) {
            chdir($this->cwd);
        }
        if ($this->dir !== null) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->dir);
        }
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- multipart() ---

    public function testMultipartWritesFieldsAndFilesInOneRequest(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('Upload')->post('https://example.com/upload')->multipart(
            fields: ['title' => 'Report ${uuid}', 'tags' => 'a,b'],
            files: [
                'report' => File::path('fixtures/report.pdf', filename: 'report-${vu_id}.pdf', contentType: 'application/pdf'),
                'avatar' => File::bytes("\x89PNG\r\n\x1a\n", contentType: 'image/png'),
                'notes' => 'notes.txt',
            ],
        );

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $request = self::dig(self::firstStep($array), 'request');
        $this->assertSame(['method', 'url', 'body_type', 'fields', 'files'], array_keys($request));
        $this->assertSame('multipart', $request['body_type']);
        $this->assertEquals((object) ['title' => 'Report ${uuid}', 'tags' => 'a,b'], $request['fields']);
        $this->assertEquals((object) [
            'report' => ['path' => 'fixtures/report.pdf', 'filename' => 'report-${vu_id}.pdf', 'content_type' => 'application/pdf'],
            'avatar' => ['content_base64' => 'iVBORw0KGgo=', 'content_type' => 'image/png'],
            'notes' => ['path' => 'notes.txt'],
        ], $request['files']);
        // The path is written as given, never made absolute.
        $this->assertStringContainsString('"path": "fixtures/report.pdf"', $test->toJson());
    }

    public function testFieldsAndFilesAreJsonObjectsEvenWithNumericNames(): void
    {
        $step = (new Step('A'))->post('https://example.com/')->multipart(fields: ['0' => 'x', '1' => 'y'], files: ['2' => 'a.txt']);

        $json = (string) json_encode($step->toArray());

        $this->assertStringContainsString('"fields":{"0":"x","1":"y"}', $json);
        $this->assertStringContainsString('"files":{"2":{"path":"a.txt"}}', $json);
    }

    public function testIntFieldValuesAreWrittenAsStrings(): void
    {
        $step = (new Step('A'))->post('https://example.com/')->multipart(fields: ['qty' => 2]);

        $this->assertEquals((object) ['qty' => '2'], self::request($step)['fields']);
    }

    public function testFieldsOnlyWritesNoFilesAndFilesOnlyWritesNoFields(): void
    {
        $fieldsOnly = self::request((new Step('A'))->post('https://example.com/')->multipart(fields: ['a' => '1'], files: []));
        $filesOnly = self::request((new Step('A'))->post('https://example.com/')->multipart(files: ['f' => 'a.txt']));

        $this->assertSame(['method', 'url', 'body_type', 'fields'], array_keys($fieldsOnly));
        $this->assertSame(['method', 'url', 'body_type', 'files'], array_keys($filesOnly));
    }

    public function testEmptyMultipartIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'A': multipart() needs at least one field or file");

        (new Step('A'))->post('https://example.com/')->multipart();
    }

    public function testANameUsedAsFieldAndFileIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'A': multipart() name 'doc' is both a field and a file; a name is one or the other");

        (new Step('A'))->post('https://example.com/')->multipart(fields: ['doc' => 'x'], files: ['doc' => 'doc.pdf']);
    }

    /**
     * @return array<string, array{array<array-key, mixed>, array<array-key, mixed>, string}>
     */
    public static function badParts(): array
    {
        return [
            'field value not a string' => [['a' => ['x']], [], "multipart() field 'a' must be a string or an int, got array"],
            'field name with a line break' => [["a\nb" => 'x'], [], 'multipart() field name must not contain a line break (CR or LF) or NUL'],
            'file name with NUL' => [[], ["a\0b" => 'x.txt'], 'multipart() file name must not contain a line break (CR or LF) or NUL'],
            'file not a File or a path' => [[], ['f' => 42], "multipart() file 'f' must be a File or a path string, got int"],
            'blank path string' => [[], ['f' => '  '], "multipart() file 'f': File::path() path is blank"],
        ];
    }

    /**
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $files
     */
    #[DataProvider('badParts')]
    public function testBadPartsAreRefused(array $fields, array $files, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'A': " . $message);

        (new Step('A'))->post('https://example.com/')->multipart($fields, $files);
    }

    public function testMultipartOnAGetStepIsRefusedInEitherOrder(): void
    {
        try {
            (new Step('A'))->get('https://example.com/')->multipart(fields: ['a' => '1']);
            $this->fail('multipart() was accepted on a GET step');
        } catch (InvalidRequestValidationException $e) {
            $this->assertStringContainsString("step 'A': a GET request can't have a body", $e->getMessage());
        }

        $this->expectException(InvalidRequestValidationException::class);
        $this->expectExceptionMessage("step 'B': get() can't be used after a body method (json(), form(), body(), multipart() or binaryBody()): a GET request has no body");

        (new Step('B'))->multipart(fields: ['a' => '1'])->get('https://example.com/');
    }

    public function testAContentTypeHeaderIsRefusedWithMultipartInEitherOrder(): void
    {
        $before = (new Step('A'))->post('https://example.com/')->header('content-type', 'multipart/form-data')->multipart(fields: ['a' => '1']);
        $after = (new Step('A'))->post('https://example.com/')->multipart(fields: ['a' => '1'])->header('Content-Type', 'text/plain');

        foreach ([$before, $after] as $step) {
            try {
                $step->toArray();
                $this->fail('a Content-Type header was written with multipart()');
            } catch (ConfigException $e) {
                $this->assertSame(
                    "step 'A': a Content-Type header can't be set with multipart(): the engine sets it, with the part boundary; remove the header",
                    $e->getMessage()
                );
            }
        }
    }

    public function testALaterBodyReplacesMultipartAndMultipartReplacesAnEarlierBody(): void
    {
        $replaced = (new Step('A'))->post('https://example.com/')->multipart(fields: ['a' => '1'], files: ['f' => 'a.txt'])->json(['x' => 1]);
        $replacing = (new Step('A'))->post('https://example.com/')->body('raw', 'text/plain')->multipart(fields: ['a' => '1']);

        $this->assertSame(['method', 'url', 'body_type', 'body_json'], array_keys(self::request($replaced)));
        $this->assertSame(['method', 'url', 'body_type', 'fields'], array_keys(self::request($replacing)));
    }

    // --- File ---

    public function testFileBytesWritesStandardBase64WithPadding(): void
    {
        $step = (new Step('A'))->post('https://example.com/')->multipart(files: [
            'a' => File::bytes("\x00\x01", filename: 'a.bin'),
            'b' => File::bytes(str_repeat("\xff", 100)),
        ]);

        $files = self::dig(self::decoded($step->toArray()), 'request', 'files');
        $this->assertSame(['content_base64' => 'AAE=', 'filename' => 'a.bin'], $files['a']);
        $base64 = self::dig($files, 'b')['content_base64'] ?? null;
        $this->assertSame(base64_encode(str_repeat("\xff", 100)), $base64);
        $this->assertStringNotContainsString("\n", $base64);
    }

    /**
     * @return array<string, array{\Closure(): File, non-empty-string}>
     */
    public static function badFiles(): array
    {
        return [
            'blank path' => [static fn (): File => File::path(' '), "File::path() path is blank; pass the file's path"],
            'path with a line break' => [static fn (): File => File::path("a\nb.txt"), 'File::path() path must not contain a line break (CR or LF) or NUL'],
            'path with NUL' => [static fn (): File => File::path("a\0b.txt"), 'File::path() path must not contain a line break (CR or LF) or NUL'],
            'path that is not UTF-8' => [static fn (): File => File::path("a\xff.txt"), 'File::path() path must be valid UTF-8'],
            'filename that is not UTF-8' => [static fn (): File => File::path('a.txt', filename: "a\xff.txt"), 'File::path() filename must be valid UTF-8'],
            'empty bytes' => [static fn (): File => File::bytes(''), 'File::bytes() needs at least one byte'],
            'blank filename' => [static fn (): File => File::path('a.txt', filename: ' '), 'File::path() filename is blank; leave it out for the default'],
            'filename with a line break' => [static fn (): File => File::bytes(self::SECRET_BYTES, filename: "a\r.bin"), 'File::bytes() filename must not contain a line break (CR or LF) or NUL'],
            'content type without a subtype' => [static fn (): File => File::bytes(self::SECRET_BYTES, contentType: 'image'), "File::bytes() content type must be a media type such as 'image/png'"],
            'content type with a line break' => [static fn (): File => File::path('a.txt', contentType: "text/plain\n"), 'File::path() content type must not contain a line break (CR or LF) or NUL'],
        ];
    }

    /**
     * @param \Closure(): File $make
     * @param non-empty-string $message
     */
    #[DataProvider('badFiles')]
    public function testBadFilesAreRefused(\Closure $make, string $message): void
    {
        try {
            $make();
            $this->fail('the file was accepted');
        } catch (ConfigException $e) {
            $this->assertStringStartsWith($message, $e->getMessage());
        }
    }

    public function testFileBytesStayOutOfMessagesAndTraces(): void
    {
        $this->assertThrowsWithoutTheBytes(static fn (): File => File::bytes(self::SECRET_BYTES, filename: "a\r.bin"), withArguments: true);
        $this->assertThrowsWithoutTheBytes(static fn (): File => File::bytes(self::SECRET_BYTES, contentType: 'image'), withArguments: true);
        // Not even through multipart().
        $this->assertThrowsWithoutTheBytes(
            static fn (): Step => (new Step('A'))->get('https://example.com/')->multipart(files: ['f' => File::bytes(self::SECRET_BYTES)]),
            withArguments: false
        );
        $this->assertStringNotContainsString('SENTINEL', print_r(File::bytes(self::SECRET_BYTES), true));
    }

    public function testContentTypesWithParametersAreAccepted(): void
    {
        $file = File::bytes('x', contentType: 'text/plain; charset=utf-8');

        $this->assertSame('text/plain; charset=utf-8', $file->toArray()['content_type'] ?? null);
    }

    // --- binaryBody() ---

    public function testBinaryBodyWritesBodyBase64AndTheContentTypeWithoutABodyType(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('Put')->put('https://example.com/blob')->binaryBody("\x00\x01\x02\x03\x04");
        $test->scenario('S2')->step('Put')->put('https://example.com/img')->binaryBody("\x89PNG", contentType: 'image/png');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals(
            ['method' => 'PUT', 'url' => 'https://example.com/blob', 'headers' => (object) ['Content-Type' => 'application/octet-stream'], 'body_base64' => 'AAECAwQ='],
            self::firstStep($array)['request']
        );
        $this->assertEquals((object) ['Content-Type' => 'image/png'], self::dig($array, 'scenarios', 1, 'steps', 0, 'request')['headers']);
    }

    public function testBinaryBodyAndBodyReplaceEachOther(): void
    {
        $binaryLast = (new Step('A'))->post('https://example.com/')->body('text', 'text/plain')->binaryBody("\x01");
        $bodyLast = (new Step('A'))->post('https://example.com/')->binaryBody("\x01")->body('text', 'text/plain');

        $this->assertEquals(
            ['method' => 'POST', 'url' => 'https://example.com/', 'headers' => (object) ['Content-Type' => 'application/octet-stream'], 'body_base64' => 'AQ=='],
            self::request($binaryLast)
        );
        $this->assertEquals(
            ['method' => 'POST', 'url' => 'https://example.com/', 'headers' => (object) ['Content-Type' => 'text/plain'], 'body_type' => 'raw', 'body' => 'text'],
            self::request($bodyLast)
        );
    }

    public function testAContentTypeHeaderWinsOverBinaryBodysInEitherOrder(): void
    {
        $before = (new Step('A'))->post('https://example.com/')->header('Content-Type', 'image/webp')->binaryBody("\x01");
        $after = (new Step('A'))->post('https://example.com/')->binaryBody("\x01")->header('Content-Type', 'image/webp');

        foreach ([$before, $after] as $step) {
            $this->assertEquals((object) ['Content-Type' => 'image/webp'], self::request($step)['headers']);
        }
    }

    public function testBinaryBodyIsRefusedWhenEmptyOrOnAGetStep(): void
    {
        try {
            (new Step('A'))->post('https://example.com/')->binaryBody('');
            $this->fail('an empty binaryBody() was accepted');
        } catch (ConfigException $e) {
            $this->assertSame("step 'A': binaryBody() needs at least one byte; to send an empty body, use body('', contentType: ...)", $e->getMessage());
        }

        $this->expectException(InvalidRequestValidationException::class);
        $this->expectExceptionMessage("step 'A': a GET request can't have a body");

        (new Step('A'))->get('https://example.com/')->binaryBody(self::SECRET_BYTES);
    }

    public function testBinaryBodyRefusesABadContentType(): void
    {
        foreach ([
            ' ' => "the content type must not be blank; pass one such as 'image/png'",
            "image/png\r\nX-Id: 1" => 'Header value cannot contain CR or LF characters',
        ] as $contentType => $message) {
            try {
                (new Step('A'))->post('https://example.com/')->binaryBody("\x01", contentType: $contentType);
                $this->fail('a bad content type was accepted');
            } catch (InvalidRequestValidationException $e) {
                $this->assertSame("step 'A': " . $message, $e->getMessage());
            }
        }
    }

    public function testBinaryBodyBytesStayOutOfTraces(): void
    {
        $this->assertThrowsWithoutTheBytes(static fn (): Step => (new Step('A'))->get('https://example.com/')->binaryBody(self::SECRET_BYTES), withArguments: true);
    }

    // --- binaryResponse() ---

    public function testBinaryResponseWritesResponseTypeBetweenDiscardBodyAndCookies(): void
    {
        $step = (new Step('A'))->get('https://example.com/logo.png')
            ->binaryResponse()
            ->checkBodyContains('PNG')
            ->checkBodySize(atLeast: 10)
            ->extractRegex('marker', 'VT[A-Z]+')
            ->discardBody(false)
            ->cookies(['a' => '1']);

        $array = $step->toArray();

        $this->assertSame('binary', $array['response_type']);
        $this->assertSame(['name', 'request', 'extract', 'checks', 'discard_body', 'response_type', 'cookies'], array_keys($array));
    }

    /**
     * @return array<string, array{\Closure(Step): Step, string}>
     */
    public static function textReaders(): array
    {
        return [
            'json check' => [static fn (Step $s): Step => $s->checkJsonExists('id'), 'checks[0] (a json check)'],
            'html check' => [static fn (Step $s): Step => $s->checkHtmlExists('h1'), 'checks[0] (an html check)'],
            'json extractor' => [static fn (Step $s): Step => $s->extractJson('id', 'id'), 'extract[0] (a json extractor)'],
            'html extractor' => [static fn (Step $s): Step => $s->extractHtml('title', 'h1'), 'extract[0] (an html extractor)'],
        ];
    }

    /**
     * @param \Closure(Step): Step $add
     */
    #[DataProvider('textReaders')]
    public function testBinaryResponseIsRefusedWithJsonAndHtmlReadersInEitherOrder(\Closure $add, string $reader): void
    {
        $before = $add((new Step('A'))->get('https://example.com/'))->binaryResponse();
        $after = $add((new Step('A'))->get('https://example.com/')->binaryResponse());

        foreach ([$before, $after] as $step) {
            try {
                $step->toArray();
                $this->fail('binaryResponse() was written with ' . $reader);
            } catch (ConfigException $e) {
                $this->assertSame(
                    "step 'A': binaryResponse() cannot be combined with {$reader}, which reads the body as text; remove one of them",
                    $e->getMessage()
                );
            }
        }
    }

    public function testBinaryResponseIsAllowedWithAnAssert(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('A')->get('https://example.com/')->binaryResponse()->assert('len(body) > 0', name: 'has body');

        $array = self::decoded($test->toArray());

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame('binary', self::dig($array, 'scenarios', 0, 'steps', 0)['response_type'] ?? null);
    }

    // --- missing files at run() and cloud() ---

    /**
     * @return array<string, array{\Closure(VoltTest): mixed}>
     */
    public static function runs(): array
    {
        return [
            'run' => [static fn (VoltTest $t): mixed => $t->run()],
            'cloud' => [static fn (VoltTest $t): mixed => $t->cloud(apiKey: 'vt_test')],
        ];
    }

    /**
     * @param \Closure(VoltTest): mixed $start
     */
    #[DataProvider('runs')]
    public function testAMissingPathFileIsRefusedBeforeTheEngineStarts(\Closure $start): void
    {
        $this->inTempDir();
        $test = VoltTest::create('T');
        $test->scenario('Checkout')->step('Upload')->post('https://example.com/upload')
            ->multipart(fields: ['a' => '1'], files: ['avatar' => File::path('missing/avatar.png'), 'b' => File::bytes('x')]);
        $processManager = self::fakeEngine($test);
        // toArray() does not look at the file.
        $this->assertSame('missing/avatar.png', self::dig(self::decoded($test->toArray()), 'scenarios', 0, 'steps', 0, 'request', 'files', 'avatar')['path'] ?? null);

        try {
            $start($test);
            $this->fail('the test started without its file');
        } catch (ConfigException $e) {
            $this->assertSame(
                "scenario 'Checkout', step 'Upload': multipart file 'avatar' not found: 'missing/avatar.png'; "
                    . 'a relative path is read from the current directory',
                $e->getMessage()
            );
        }
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testAFileOfAReplacedMultipartBodyIsNotLookedFor(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('Upload')->post('https://example.com/')->multipart(files: ['f' => 'missing/a.txt'])->json(['x' => 1]);
        $processManager = self::fakeEngine($test);

        $test->run();

        $definition = self::decoded(json_decode($processManager->getWrittenInput()));
        $this->assertSame(['method', 'url', 'body_type', 'body_json'], array_keys(self::dig(self::firstStep($definition), 'request')));
    }

    public function testADirectoryIsNotAFile(): void
    {
        $dir = $this->inTempDir();
        $test = VoltTest::create('T');
        $test->scenario('S')->step('Upload')->post('https://example.com/')->multipart(files: ['f' => $dir]);
        self::fakeEngine($test);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'S', step 'Upload': multipart file 'f' is not a regular file: '{$dir}'");

        $test->run();
    }

    /**
     * @param \Closure(VoltTest): mixed $start
     */
    #[DataProvider('runs')]
    public function testARelativePathIsReadFromTheCurrentDirectoryAndWrittenAsGiven(\Closure $start): void
    {
        $this->inTempDir();
        file_put_contents('upload.txt', 'hello');
        // A path is not a template: ${x} is part of the file name.
        file_put_contents('${x}.txt', 'hello');
        $test = VoltTest::create('T');
        $test->scenario('S')->step('Upload')->post('https://example.com/')
            ->multipart(files: ['f' => File::path('upload.txt'), 'g' => File::path('./${x}.txt')]);
        $processManager = self::fakeEngine($test);

        $result = $start($test);

        $definition = $processManager->getWrittenInput();
        if ($result instanceof CloudClient) {
            $held = (new \ReflectionProperty(CloudClient::class, 'definition'))->getValue($result);
            $this->assertInstanceOf(\SensitiveParameterValue::class, $held);
            $definition = $held->getValue();
            $this->assertIsString($definition);
        }
        $this->assertSame('2.0', self::decoded(json_decode($definition, true, 512, JSON_THROW_ON_ERROR))['schema_version'] ?? null);
        $this->assertStringContainsString('"path": "upload.txt"', $definition);
        $this->assertStringContainsString('"path": "./${x}.txt"', $definition);
        $this->assertStringNotContainsString((string) getcwd(), $definition);
    }

    public function testAPathWithAReferenceIsCheckedAsWritten(): void
    {
        $this->inTempDir();
        $test = VoltTest::create('T');
        $test->scenario('S')->step('Upload')->post('https://example.com/')->multipart(files: ['f' => '${dir}/a.txt']);
        self::fakeEngine($test);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("multipart file 'f' not found: '\${dir}/a.txt'");

        $test->run();
    }

    /**
     * @param \Closure(VoltTest): mixed $start
     */
    #[DataProvider('runs')]
    public function testAMissingFileOfAnImportedTestIsRefusedInAStepGroupToo(\Closure $start): void
    {
        $this->inTempDir();
        file_put_contents('here.txt', 'x');
        $test = VoltTest::fromJson((string) json_encode([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'duration' => '30s',
            'scenarios' => [[
                'name' => 'Imported',
                'steps' => [
                    ['name' => 'Fine', 'request' => ['method' => 'POST', 'url' => 'https://e.example/', 'body_type' => 'multipart', 'files' => ['a' => ['path' => 'here.txt']]]],
                    ['name' => 'Loop', 'repeat' => ['until' => 'true', 'max' => 2], 'steps' => [
                        ['name' => 'Inner', 'request' => ['method' => 'POST', 'url' => 'https://e.example/', 'body_type' => 'multipart', 'files' => ['doc' => ['path' => 'gone.pdf']]]],
                    ]],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));
        $processManager = self::fakeEngine($test);
        $before = $test->toJson();

        try {
            $start($test);
            $this->fail('the imported test started without its file');
        } catch (ConfigException $e) {
            $this->assertSame(
                "scenario 'Imported', step 'Inner': multipart file 'doc' not found: 'gone.pdf'; a relative path is read from the current directory",
                $e->getMessage()
            );
        }
        $this->assertFalse($processManager->wasProcessStarted());
        $this->assertSame($before, $test->toJson());
    }

    public function testTheImportedStepsStayOutOfTheMissingFileTrace(): void
    {
        $this->inTempDir();
        $test = VoltTest::fromJson((string) json_encode([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'duration' => '30s',
            'scenarios' => [[
                'name' => 'Imported',
                'steps' => [
                    ['name' => 'Loop', 'repeat' => ['until' => 'true', 'max' => 2], 'steps' => [[
                        'name' => 'Inner',
                        'cookies' => ['session' => 'zzSECRETcookie'],
                        'request' => [
                            'method' => 'POST',
                            'url' => 'https://e.example/',
                            'headers' => ['Authorization' => 'Bearer zzSECRETtoken'],
                            'body_type' => 'multipart',
                            'files' => ['doc' => ['path' => 'gone.pdf']],
                        ],
                    ]]],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));
        self::fakeEngine($test);

        $this->assertThrowsWithout(static fn (): mixed => $test->run(), ['zzSECRET'], withArguments: true);
    }

    public function testAnImportedFileThatIsNotAPathIsLeftToTheEngine(): void
    {
        $test = VoltTest::fromJson((string) json_encode([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'duration' => '30s',
            'scenarios' => [[
                'name' => 'Imported',
                'steps' => [
                    ['name' => 'Inline', 'request' => ['method' => 'POST', 'url' => 'https://e.example/', 'body_type' => 'multipart', 'files' => [
                        'a' => ['content_base64' => 'AA=='],
                        'b' => ['path' => 42],
                        'c' => 'not an object',
                        'd' => ['path' => ''],
                        'e' => ['path' => "gone.pdf\0"],
                    ]]],
                    ['name' => 'Odd', 'request' => ['method' => 'POST', 'url' => 'https://e.example/', 'files' => 'x']],
                    ['name' => 'Odd group', 'steps' => 'x'],
                ],
            ]],
        ], JSON_THROW_ON_ERROR));
        $processManager = self::fakeEngine($test);

        $test->run();

        $this->assertTrue($processManager->wasProcessStarted());
    }

    // --- helpers ---

    /**
     * Runs $call with exception arguments on and checks the message and every frame's arguments
     * outside the tests for the secret bytes, in base64 too.
     */
    private function assertThrowsWithoutTheBytes(\Closure $call, bool $withArguments): void
    {
        $this->assertThrowsWithout($call, ['SENTINEL', base64_encode(self::SECRET_BYTES)], $withArguments);
    }

    /**
     * Runs $call with exception arguments on and checks the message and every frame's arguments
     * outside the tests for each of $secrets.
     *
     * @param list<string> $secrets
     */
    private function assertThrowsWithout(\Closure $call, array $secrets, bool $withArguments): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            $call();
            $this->fail('Nothing was thrown');
        } catch (VoltTestException $e) {
            $arguments = '';
            foreach ($e->getTrace() as $frame) {
                if (! str_starts_with($frame['class'] ?? '', 'Tests\\') && ! str_starts_with($frame['class'] ?? '', 'PHPUnit\\')) {
                    $arguments .= print_r($frame['args'] ?? [], true);
                }
            }
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $e->getMessage() . $e->getTraceAsString() . $arguments);
            }
            if ($withArguments) {
                $this->assertStringContainsString('SensitiveParameterValue', $arguments, 'The trace has no arguments to check');
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    private function inTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/volt-test-multipart-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir));
        $this->dir = (string) realpath($dir);
        $this->cwd = (string) getcwd();
        $this->assertTrue(chdir($this->dir));

        return $this->dir;
    }

    private static function fakeEngine(VoltTest $test): TestableProcessManager
    {
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        return $processManager;
    }

    /**
     * @param array<array-key, mixed> $array
     *
     * @return array<array-key, mixed>
     */
    private static function firstStep(array $array): array
    {
        return self::dig($array, 'scenarios', 0, 'steps', 0);
    }

    /**
     * The step's request as toArray() writes it.
     *
     * @return array<array-key, mixed>
     */
    private static function request(Step $step): array
    {
        return self::dig($step->toArray(), 'request');
    }

    /**
     * $value as JSON decodes it, objects as arrays.
     *
     * @return array<array-key, mixed>
     */
    private static function decoded(mixed $value): array
    {
        $decoded = json_decode((string) json_encode($value), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * The array at $keys under $value, asserting each level is an array.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function dig(array $value, string|int ...$keys): array
    {
        foreach ($keys as $key) {
            $value = $value[$key] ?? null;
            self::assertIsArray($value, (string) $key);
        }

        return $value;
    }
}
