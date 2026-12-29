<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\InvalidRequestValidationException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * The request API of a step: URL-only verbs, json(), form(), body(), header(), bearer(),
 * basicAuth() and thinkTime(), checked against the exact toJson() text.
 */
class StepRequestTest extends TestCase
{
    private const BASE = 'https://shop.example.com';

    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];
    private const SENTINEL = 'zzSENTINELheadervalue';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- verbs ---

    /**
     * @return array<string, array{string}>
     */
    public static function verbs(): array
    {
        $verbs = [];
        foreach (self::VERBS as $verb) {
            $verbs[$verb] = [$verb];
        }

        return $verbs;
    }

    #[DataProvider('verbs')]
    public function testVerbTakesOnlyAUrl(string $verb): void
    {
        $parameters = (new \ReflectionMethod(Step::class, $verb))->getParameters();

        $this->assertCount(1, $parameters);
        $this->assertSame('url', $parameters[0]->getName());
        $this->assertSame('string', (string) $parameters[0]->getType());
    }

    #[DataProvider('verbs')]
    public function testVerbWithAnExtraArgumentThrowsNamingTheVerb(string $verb): void
    {
        $step = new Step('Login');
        $arguments = [self::BASE . '/login', '{"email":"a@b.c"}'];

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "step 'Login': {$verb}() takes only a URL in 2.0; pass the body with json(), form() or body()"
        );

        $step->{$verb}(...$arguments);
    }

    public function testStepWithoutAVerbNamesTheStep(): void
    {
        $test = $this->test();
        $test->scenario('S')->step('Login')->json(['a' => 1]);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Login': no request: call get(), post() or another verb with the URL");

        $test->toJson();
    }

    public function testRemovedStepMethodsAreGone(): void
    {
        $this->assertFalse((new \ReflectionClass(Step::class))->hasMethod('setThinkTime'));
    }

    // --- URL rule (the contract's step URL rule) ---

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedUrls(): array
    {
        return [
            'https' => ['https://api.example.com/items'],
            'http' => ['http://localhost:8080'],
            'upper-case scheme' => ['HTTPS://X'],
            'mixed-case scheme' => ['HtTp://x'],
            'templated host' => ['https://${host}/'],
            'expression with spaces' => ['https://api.example.com/items/${expr: iteration % 3 + 1}'],
            'starts with a reference' => ['${base}/a'],
            'only a reference' => ['${BASE_URL}'],
            'path' => ['/login'],
            'root path' => ['/'],
            'path with query' => ['/search?q=red shoes'],
            'space after scheme' => ['https:// '],
        ];
    }

    #[DataProvider('acceptedUrls')]
    public function testAcceptedUrl(string $url): void
    {
        $this->assertSame($url, $this->request((new Step('S'))->get($url))['url']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'empty' => [''],
            'scheme only' => ['http://'],
            'https scheme only' => ['https://'],
            'protocol-relative' => ['//cdn'],
            'bare path' => ['login'],
            'ftp' => ['ftp://x'],
            'leading space' => [' https://x'],
            'one slash' => ['http:/x'],
            'dollar only' => ['$'],
            'dollar without brace' => ['$base/a'],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function testRefusedUrl(string $url): void
    {
        $step = new Step('Home');

        try {
            $step->get($url);
            $this->fail("get('{$url}') was accepted");
        } catch (InvalidRequestValidationException $e) {
            $this->assertStringStartsWith("step 'Home': the URL ", $e->getMessage());
            $this->assertStringEndsWith("got '{$url}'", $e->getMessage());
        }
    }

    // --- json() ---

    public function testJsonArrayKeepsTypes(): void
    {
        $json = $this->stepJson('Json', static fn (Step $s) => $s->post('/login')->json([
            'price' => 19.9,
            'whole' => 10.0,
            'qty' => 2,
            'ok' => true,
            'none' => null,
            'email' => '${email}',
            'note' => 'a/b é "q"',
            'tags' => ['a', 1, [false]],
            'empty' => (object) [],
            'list' => [],
            'nested' => (object) ['x' => (object) ['y' => 1.5]],
        ]));

        $this->assertSame($this->expected('Json', <<<'JSON'
            {
                "method": "POST",
                "url": "/login",
                "body_type": "json",
                "body_json": {
                    "price": 19.9,
                    "whole": 10.0,
                    "qty": 2,
                    "ok": true,
                    "none": null,
                    "email": "${email}",
                    "note": "a/b é \"q\"",
                    "tags": [
                        "a",
                        1,
                        [
                            false
                        ]
                    ],
                    "empty": {},
                    "list": [],
                    "nested": {
                        "x": {
                            "y": 1.5
                        }
                    }
                }
            }
            JSON), $json);
    }

    public function testJsonEmptyArrayIsAJsonArrayAndEmptyObjectIsAnObject(): void
    {
        $this->assertStringContainsString('"body_json": []', $this->stepJson('A', static fn (Step $s) => $s->post('/a')->json([])));
        $this->assertStringContainsString(
            "\"body_json\": {\n" . str_repeat(' ', 28) . '"data": {}',
            $this->stepJson('O', static fn (Step $s) => $s->post('/a')->json(['data' => (object) []]))
        );
    }

    public function testJsonListIsWrittenAsAJsonArray(): void
    {
        $this->assertStringContainsString(
            "\"body_json\": [\n",
            $this->stepJson('L', static fn (Step $s) => $s->post('/a')->json([['id' => 1], ['id' => 2]]))
        );
    }

    public function testJsonStringIsARawBodyWithApplicationJson(): void
    {
        $json = $this->stepJson('Raw', static fn (Step $s) => $s->post('/login')->json('{"qty": ${qty}}'));

        $this->assertSame($this->expected('Raw', <<<'JSON'
            {
                "method": "POST",
                "url": "/login",
                "headers": {
                    "Content-Type": "application/json"
                },
                "body_type": "raw",
                "body": "{\"qty\": ${qty}}"
            }
            JSON), $json);
    }

    /**
     * @return array<string, array{array<array-key, mixed>, non-empty-string}>
     */
    public static function refusedJsonValues(): array
    {
        return [
            'NAN' => [['a' => NAN], "step 'Bad': json() value at body['a'] must be a finite number, got NAN"],
            'INF' => [['a' => ['b' => INF]], "step 'Bad': json() value at body['a']['b'] must be a finite number, got INF"],
            '-INF' => [[-INF], "step 'Bad': json() value at body[0] must be a finite number, got -INF"],
            'object' => [['when' => new \DateTimeImmutable()], "step 'Bad': json() value at body['when'] must be a string, number, true/false, null, array or \\stdClass, got DateTimeImmutable"],
            'object in a stdClass' => [['o' => (object) ['c' => new \ArrayObject()]], "step 'Bad': json() value at body['o']['c'] must be"],
            'invalid UTF-8 value' => [['a' => "\xB1\x31"], "step 'Bad': json() body can't be written as JSON: Malformed UTF-8"],
            'invalid UTF-8 key' => [["\xB1" => 1], "step 'Bad': json() body can't be written as JSON: Malformed UTF-8"],
        ];
    }

    /**
     * @param array<array-key, mixed> $body
     * @param non-empty-string $message
     */
    #[DataProvider('refusedJsonValues')]
    public function testJsonRefusesValuesItCantWrite(array $body, string $message): void
    {
        $step = (new Step('Bad'))->post(self::BASE);

        try {
            $step->json($body);
            $this->fail('json() accepted the value');
        } catch (ConfigException $e) {
            $this->assertStringStartsWith($message, $e->getMessage());
        }
        $this->assertArrayNotHasKey('body_type', $this->request($step));
    }

    public function testJsonRefusesAStdClassThatContainsItself(): void
    {
        $o = new \stdClass();
        $o->self = $o;

        $this->assertJsonTooDeep(['a' => $o]);
    }

    public function testJsonRefusesAnArrayThatContainsItself(): void
    {
        $a = [];
        $a['self'] = &$a;

        $this->assertJsonTooDeep($a);
    }

    public function testJsonOneLevelOverTheDepthLimitThrowsNamingTheStep(): void
    {
        $this->assertJsonTooDeep($this->nested(self::maxJsonDepth() + 1));
    }

    public function testJsonAtTheDepthLimitIsWrittenByToJsonAndReadsBackEqual(): void
    {
        $body = $this->nested(self::maxJsonDepth());
        $test = $this->test();
        $test->scenario('S')->step('Deep')->post('/deep')->json($body);

        $read = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        foreach (['scenarios', 0, 'steps', 0, 'request', 'body_json'] as $key) {
            $this->assertIsArray($read);
            $this->assertArrayHasKey($key, $read);
            $read = $read[$key];
        }

        $this->assertSame($body, $read);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function assertJsonTooDeep(array $body): void
    {
        $step = (new Step('Deep'))->post(self::BASE);

        try {
            $step->json($body);
            $this->fail('json() accepted the value');
        } catch (ConfigException $e) {
            $this->assertSame(sprintf(
                "step 'Deep': json() body is nested more than %d levels deep or contains itself",
                self::maxJsonDepth()
            ), $e->getMessage());
        }
        $this->assertArrayNotHasKey('body_type', $this->request($step));
    }

    private static function maxJsonDepth(): int
    {
        $depth = (new \ReflectionClassConstant(Step::class, 'MAX_JSON_DEPTH'))->getValue();
        self::assertIsInt($depth);

        return $depth;
    }

    /**
     * A list $depth arrays deep, e.g. 2 gives [[1]].
     *
     * @return array<array-key, mixed>
     */
    private function nested(int $depth): array
    {
        $value = [1];
        for ($i = 1; $i < $depth; $i++) {
            $value = [$value];
        }

        return $value;
    }

    // --- form() ---

    public function testFormWritesValuesAsGivenAndIntsAsStrings(): void
    {
        $json = $this->stepJson('Form', static fn (Step $s) => $s->post('/cart')->form([
            'product_id' => '42',
            'qty' => 2,
            'note' => 'red & blue',
            'email' => '${email}',
            'q' => 'a+b=c%20d',
            7 => 'numeric name',
        ]));

        $this->assertSame($this->expected('Form', <<<'JSON'
            {
                "method": "POST",
                "url": "/cart",
                "body_type": "form",
                "fields": {
                    "product_id": "42",
                    "qty": "2",
                    "note": "red & blue",
                    "email": "${email}",
                    "q": "a+b=c%20d",
                    "7": "numeric name"
                }
            }
            JSON), $json);
    }

    public function testFormFieldsAreAlwaysAJsonObject(): void
    {
        $this->assertStringContainsString('"fields": {}', $this->stepJson('E', static fn (Step $s) => $s->post('/a')->form([])));
        $this->assertStringContainsString(
            "\"fields\": {\n",
            $this->stepJson('L', static fn (Step $s) => $s->post('/a')->form(['a', 'b']))
        );
        $this->assertStringContainsString('"0": "a"', $this->stepJson('L', static fn (Step $s) => $s->post('/a')->form(['a'])));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function refusedFormValues(): array
    {
        return [
            'bool' => [true, 'bool'],
            'float' => [1.5, 'float'],
            'null' => [null, 'null'],
            'array' => [['x'], 'array'],
            'object' => [new \stdClass(), 'stdClass'],
        ];
    }

    #[DataProvider('refusedFormValues')]
    public function testFormRefusesValuesThatAreNotStringsOrInts(mixed $value, string $type): void
    {
        $step = (new Step('Cart'))->post(self::BASE);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Cart': form() field 'qty' must be a string or an int, got {$type}");

        $step->form(['ok' => '1', 'qty' => $value]);
    }

    // --- body() ---

    public function testBodySendsTheStringWithItsContentType(): void
    {
        $json = $this->stepJson('Import', static fn (Step $s) => $s->put('/import')->body('<order id="${id}"/>', contentType: 'application/xml'));

        $this->assertSame($this->expected('Import', <<<'JSON'
            {
                "method": "PUT",
                "url": "/import",
                "headers": {
                    "Content-Type": "application/xml"
                },
                "body_type": "raw",
                "body": "<order id=\"${id}\"/>"
            }
            JSON), $json);
    }

    public function testBodyParameterIsNamedContentType(): void
    {
        $parameters = (new \ReflectionMethod(Step::class, 'body'))->getParameters();

        $this->assertSame(['body', 'contentType'], array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $parameters));
    }

    /**
     * An empty body and a body of "0" are bodies: the type and the Content-Type are written.
     *
     * @return array<string, array{\Closure(Step): Step, string, string}>
     */
    public static function smallBodies(): array
    {
        return [
            'empty body()' => [static fn (Step $s) => $s->body('', 'text/plain'), 'text/plain', ''],
            'empty json()' => [static fn (Step $s) => $s->json(''), 'application/json', ''],
            'zero body()' => [static fn (Step $s) => $s->body('0', 'text/plain'), 'text/plain', '0'],
        ];
    }

    /**
     * @param \Closure(Step): Step $setBody
     */
    #[DataProvider('smallBodies')]
    public function testSmallBodiesAreWritten(\Closure $setBody, string $contentType, string $body): void
    {
        $step = $setBody((new Step('Post'))->post('/a'));

        $this->assertEquals(
            ['method' => 'POST', 'url' => '/a', 'headers' => (object) ['Content-Type' => $contentType], 'body_type' => 'raw', 'body' => $body],
            $step->toArray()['request']
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedContentTypes(): array
    {
        return ['empty' => [''], 'blank' => ['  '], 'line break' => ["text/plain\r\nX-Evil: 1"], 'newline' => ["text/plain\n"]];
    }

    #[DataProvider('refusedContentTypes')]
    public function testBodyRefusesABlankOrMultiLineContentType(string $contentType): void
    {
        $this->expectException(InvalidRequestValidationException::class);
        $this->expectExceptionMessage("step 'Import': ");

        (new Step('Import'))->post('/a')->body('x', $contentType);
    }

    // --- Content-Type and header() ---

    /**
     * @return array<string, array{\Closure(Step): Step, array<string, string>}>
     */
    public static function contentTypeOrders(): array
    {
        return [
            'json string, then header' => [
                static fn (Step $s) => $s->json('{}')->header('Content-Type', 'application/vnd.api+json'),
                ['Content-Type' => 'application/vnd.api+json'],
            ],
            'header, then json string' => [
                static fn (Step $s) => $s->header('Content-Type', 'application/vnd.api+json')->json('{}'),
                ['Content-Type' => 'application/vnd.api+json'],
            ],
            'body, then lower-case header' => [
                static fn (Step $s) => $s->body('x', 'text/plain')->header('content-type', 'text/csv'),
                ['content-type' => 'text/csv'],
            ],
            'upper-case header, then body' => [
                static fn (Step $s) => $s->header('CONTENT-TYPE', 'text/csv')->body('x', 'text/plain'),
                ['CONTENT-TYPE' => 'text/csv'],
            ],
            'form, then header' => [
                static fn (Step $s) => $s->form(['a' => 'b'])->header('Content-type', 'application/x-www-form-urlencoded; charset=utf-8'),
                ['Content-type' => 'application/x-www-form-urlencoded; charset=utf-8'],
            ],
            'header, then json array' => [
                static fn (Step $s) => $s->header('content-TYPE', 'application/merge-patch+json')->json(['a' => 1]),
                ['content-TYPE' => 'application/merge-patch+json'],
            ],
            'json array alone' => [static fn (Step $s) => $s->json(['a' => 1])->header('Accept', '*/*'), ['Accept' => '*/*']],
            'body replaced by json array' => [
                static fn (Step $s) => $s->body('x', 'text/plain')->json(['a' => 1])->header('Accept', '*/*'),
                ['Accept' => '*/*'],
            ],
            'json string replaced by body' => [
                static fn (Step $s) => $s->json('{}')->body('x', 'text/plain'),
                ['Content-Type' => 'text/plain'],
            ],
        ];
    }

    /**
     * @param \Closure(Step): Step $build
     * @param array<string, string> $headers
     */
    #[DataProvider('contentTypeOrders')]
    public function testUserContentTypeWinsAndOnlyOneIsWritten(\Closure $build, array $headers): void
    {
        $request = $this->request($build((new Step('Post'))->patch('/a')));

        $this->assertEquals((object) $headers, $request['headers']);
    }

    public function testLaterBodyReplacesTheEarlierOne(): void
    {
        $step = (new Step('Post'))->post('/a')->form(['a' => 'b'])->body('x', 'text/plain')->json(['c' => 1]);

        $this->assertSame(
            ['method' => 'POST', 'url' => '/a', 'body_type' => 'json', 'body_json' => ['c' => 1]],
            $step->toArray()['request']
        );
    }

    public function testHeaderReplacesAHeaderWithTheSameNameInAnyCase(): void
    {
        $step = (new Step('Get'))->get('/a')
            ->header('X-Request-Id', '1')
            ->header('Accept', '*/*')
            ->header('x-request-id', '2');

        $this->assertEquals((object) ['Accept' => '*/*', 'x-request-id' => '2'], $this->request($step)['headers']);
    }

    // --- bearer() and basicAuth() ---

    public function testBearerSetsAuthorization(): void
    {
        $json = $this->stepJson('Me', static fn (Step $s) => $s->get('/me')->bearer('${env.API_TOKEN}'));

        $this->assertSame($this->expected('Me', <<<'JSON'
            {
                "method": "GET",
                "url": "/me",
                "headers": {
                    "Authorization": "Bearer ${env.API_TOKEN}"
                }
            }
            JSON), $json);
    }

    public function testBearerReplacesAnAuthorizationHeaderInAnyCase(): void
    {
        $step = (new Step('Me'))->get('/me')->header('authorization', 'Basic x')->bearer('t');

        $this->assertEquals((object) ['Authorization' => 'Bearer t'], $this->request($step)['headers']);
    }

    public function testBasicAuthSetsTheEncodedCredentials(): void
    {
        $json = $this->stepJson('Admin', static fn (Step $s) => $s->get('/admin')->basicAuth('Aladdin', 'open sesame'));

        $this->assertSame($this->expected('Admin', <<<'JSON'
            {
                "method": "GET",
                "url": "/admin",
                "headers": {
                    "Authorization": "Basic QWxhZGRpbjpvcGVuIHNlc2FtZQ=="
                }
            }
            JSON), $json);
    }

    public function testBasicAuthPasswordMayContainAColon(): void
    {
        $step = (new Step('Admin'))->get('/admin')->basicAuth('user', 'pa:ss:é');

        $this->assertEquals((object) ['Authorization' => 'Basic ' . base64_encode('user:pa:ss:é')], $this->request($step)['headers']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function basicAuthReferences(): array
    {
        return [
            'user' => ['${user}', 'secret'],
            'password' => ['admin', '${env.PASSWORD}'],
            'inside a password' => ['admin', 'pre${x}'],
        ];
    }

    #[DataProvider('basicAuthReferences')]
    public function testBasicAuthRefusesReferencesAndPointsToTheHeaderForm(string $user, string $password): void
    {
        $step = (new Step('Admin'))->get('/admin');

        try {
            $step->basicAuth($user, $password);
            $this->fail('basicAuth() accepted a ${...} value');
        } catch (ConfigException $e) {
            $this->assertStringStartsWith("step 'Admin': basicAuth() can't take a \${...} value", $e->getMessage());
            $this->assertStringContainsString("header('Authorization', 'Basic \${env.BASIC_AUTH}')", $e->getMessage());
            $this->assertStringContainsString('VOLT_TEST_ENV_BASIC_AUTH', $e->getMessage());
        }
        $this->assertArrayNotHasKey('headers', $this->request($step));
    }

    public function testBasicAuthRefusesAColonInTheUser(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Admin': basicAuth() user must not contain ':'");

        (new Step('Admin'))->get('/admin')->basicAuth('a:b', 'c');
    }

    // --- bodies on GET, HEAD and OPTIONS ---

    /**
     * @return array<string, array{string, \Closure(Step): Step}>
     */
    public static function bodylessVerbsAndBodies(): array
    {
        $bodies = [
            'json array' => static fn (Step $s) => $s->json(['a' => 1]),
            'json string' => static fn (Step $s) => $s->json('{}'),
            'form' => static fn (Step $s) => $s->form(['a' => 'b']),
            'body' => static fn (Step $s) => $s->body('x', 'text/plain'),
            'multipart' => static fn (Step $s) => $s->multipart(fields: ['a' => 'b']),
            'binary body' => static fn (Step $s) => $s->binaryBody("\x00"),
        ];
        $cases = [];
        foreach (['get', 'head', 'options'] as $verb) {
            foreach ($bodies as $name => $body) {
                $cases["{$verb}, {$name}"] = [$verb, $body];
            }
        }

        return $cases;
    }

    /**
     * @param \Closure(Step): Step $setBody
     */
    #[DataProvider('bodylessVerbsAndBodies')]
    public function testBodyAfterABodylessVerbThrows(string $verb, \Closure $setBody): void
    {
        $step = new Step('Home');
        $step->{$verb}('/a');

        $this->expectException(InvalidRequestValidationException::class);
        $this->expectExceptionMessage(sprintf("step 'Home': a %s request can't have a body", strtoupper($verb)));

        $setBody($step);
    }

    /**
     * @param \Closure(Step): Step $setBody
     */
    #[DataProvider('bodylessVerbsAndBodies')]
    public function testBodylessVerbAfterABodyThrows(string $verb, \Closure $setBody): void
    {
        $step = $setBody(new Step('Home'));

        $this->expectException(InvalidRequestValidationException::class);
        $this->expectExceptionMessage(sprintf(
            "step 'Home': %s() can't be used after a body method (json(), form(), body(), multipart() or binaryBody()): a %s request has no body",
            $verb,
            strtoupper($verb)
        ));

        $step->{$verb}('/a');
    }

    public function testDeleteMayHaveABody(): void
    {
        $step = (new Step('Delete'))->delete('/items')->json(['ids' => [1, 2]]);

        $this->assertSame('json', $this->request($step)['body_type']);
    }

    // --- thinkTime() takes what ScenarioBuilder::thinkTime() takes ---

    #[DataProviderExternal(ScenarioTest::class, 'acceptedThinkTimes')]
    public function testThinkTimeAcceptsWhatAScenarioAccepts(Duration|string $value, string $written): void
    {
        $this->assertSame($written, (new Step('Home'))->get('/a')->thinkTime($value)->toArray()['think_time']);
        $this->assertSame($written, (new ScenarioBuilder('S'))->thinkTime($value)->toArray()['think_time']);
    }

    #[DataProviderExternal(ScenarioTest::class, 'refusedThinkTimes')]
    public function testThinkTimeRefusesWhatAScenarioRefuses(string $value): void
    {
        $step = (new Step('Home'))->get('/a');

        try {
            $step->thinkTime($value);
            $this->fail("thinkTime('{$value}') was accepted");
        } catch (ConfigException $e) {
            $this->assertStringStartsWith("step 'Home': think_time ", $e->getMessage());
            $this->assertStringEndsWith("got '{$value}'", $e->getMessage());
            $this->assertInstanceOf(VoltTestException::class, $e->getPrevious());
        }
        $this->assertArrayNotHasKey('think_time', $step->toArray());
    }

    #[DataProviderExternal(ScenarioTest::class, 'acceptedThinkTimePairs')]
    public function testThinkTimeWithAMaximumAcceptsWhatAScenarioAccepts(Duration|string $min, Duration|string $max, string $written): void
    {
        $this->assertSame($written, (new Step('Home'))->get('/a')->thinkTime($min, $max)->toArray()['think_time']);
    }

    #[DataProviderExternal(ScenarioTest::class, 'thinkTimePairsWithABadArgument')]
    public function testThinkTimeWithAMaximumRefusesWhatAScenarioRefuses(Duration|string $min, Duration|string $max, string $quoted): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Home': think_time must be one duration per argument when a maximum is given, such as '1s' and '3s', got '{$quoted}'");

        (new Step('Home'))->get('/a')->thinkTime($min, $max);
    }

    public function testThinkTimeHasTheScenarioSignature(): void
    {
        $step = new \ReflectionMethod(Step::class, 'thinkTime');
        $scenario = new \ReflectionMethod(ScenarioBuilder::class, 'thinkTime');

        $describe = static fn (\ReflectionMethod $m): array => array_map(
            static fn (\ReflectionParameter $p): string => $p->getName() . ':' . $p->getType(),
            $m->getParameters()
        );
        $this->assertSame($describe($scenario), $describe($step));
    }

    public function testStepWithoutThinkTimeWritesNone(): void
    {
        $this->assertArrayNotHasKey('think_time', (new Step('Home'))->get('/a')->toArray());
    }

    // --- the example from the public issue ---

    public function testIssueExampleBuildsAsWritten(): void
    {
        $test = VoltTest::create('Shop');
        $test->target('https://shop.example.com');

        $test->scenario('Buyer')->steps(function (Steps $s) {
            $s->step('Login')
                ->post('/login')
                ->json(['email' => '${email}', 'remember' => true]);

            $s->step('Add to cart')
                ->post('/cart')
                ->bearer('${env.API_TOKEN}')
                ->form(['product_id' => '42', 'note' => 'red & blue']);

            $s->step('Import')
                ->put('/import')
                ->header('X-Request-Id', '${uuid}')
                ->body('<order id="1"/>', contentType: 'application/xml');
        });

        $this->assertSame(<<<'JSON'
            {
                "schema_version": "2.0",
                "name": "Shop",
                "virtual_users": 1,
                "target": {
                    "url": "https://shop.example.com",
                    "base_url": "https://shop.example.com"
                },
                "thresholds": [
                    "failed < 1"
                ],
                "scenarios": [
                    {
                        "name": "Buyer",
                        "description": "",
                        "steps": [
                            {
                                "name": "Login",
                                "request": {
                                    "method": "POST",
                                    "url": "/login",
                                    "body_type": "json",
                                    "body_json": {
                                        "email": "${email}",
                                        "remember": true
                                    }
                                }
                            },
                            {
                                "name": "Add to cart",
                                "request": {
                                    "method": "POST",
                                    "url": "/cart",
                                    "headers": {
                                        "Authorization": "Bearer ${env.API_TOKEN}"
                                    },
                                    "body_type": "form",
                                    "fields": {
                                        "product_id": "42",
                                        "note": "red & blue"
                                    }
                                }
                            },
                            {
                                "name": "Import",
                                "request": {
                                    "method": "PUT",
                                    "url": "/import",
                                    "headers": {
                                        "X-Request-Id": "${uuid}",
                                        "Content-Type": "application/xml"
                                    },
                                    "body_type": "raw",
                                    "body": "<order id=\"1\"/>"
                                }
                            }
                        ]
                    }
                ]
            }
            JSON, $test->toJson());
    }

    // --- helpers ---

    private function test(): VoltTest
    {
        return VoltTest::create('T')->target(self::BASE);
    }

    /**
     * toJson() of a test with one scenario 'S' and the one step $build sets up.
     *
     * @param \Closure(Step): Step $build
     */
    private function stepJson(string $name, \Closure $build): string
    {
        $test = $this->test();
        $build($test->scenario('S')->step($name));

        return $test->toJson();
    }

    /**
     * The toJson() text of stepJson(), with the request written as pretty JSON from column 0.
     */
    private function expected(string $stepName, string $request): string
    {
        $indented = str_replace("\n", "\n" . str_repeat(' ', 20), $request);

        return <<<JSON
            {
                "schema_version": "2.0",
                "name": "T",
                "virtual_users": 1,
                "target": {
                    "url": "https://shop.example.com",
                    "base_url": "https://shop.example.com"
                },
                "thresholds": [
                    "failed < 1"
                ],
                "scenarios": [
                    {
                        "name": "S",
                        "description": "",
                        "steps": [
                            {
                                "name": "{$stepName}",
                                "request": {$indented}
                            }
                        ]
                    }
                ]
            }
            JSON;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function request(Step $step): array
    {
        $request = $step->toArray()['request'];
        $this->assertIsArray($request);

        return $request;
    }

    public function testMessagesAndTracesNeverHoldAHeaderValue(): void
    {
        $calls = [
            'header string' => static fn (Step $s): Step => $s->header('X-Token', self::SENTINEL . "\n"),
            'header list' => static fn (Step $s): Step => $s->header('X-Token', [self::SENTINEL, "bad\n"]),
            'bearer' => static fn (Step $s): Step => $s->bearer(self::SENTINEL . "\n"),
            'basicAuth' => static fn (Step $s): Step => $s->basicAuth(self::SENTINEL . ':user', self::SENTINEL),
        ];

        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ($calls as $label => $call) {
                try {
                    $call(new Step('Login'));
                    $this->fail("$label: expected an exception");
                } catch (ConfigException|InvalidRequestValidationException $e) {
                    $this->assertStringNotContainsString(self::SENTINEL, $e->getMessage(), $label);
                    $trace = print_r($e->getTrace(), true);
                    $this->assertStringNotContainsString(self::SENTINEL, $trace, $label);
                    $this->assertStringContainsString('SensitiveParameterValue', $trace, $label);
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }
}
