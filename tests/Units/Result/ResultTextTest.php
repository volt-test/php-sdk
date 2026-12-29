<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Result\Result;
use VoltTest\Result\ResultText;

/**
 * The text run() prints. files/result/printed has results of the real engine with the text of each,
 * and files/result/error-texts.json its error texts; see files/result/SOURCE.md.
 */
class ResultTextTest extends TestCase
{
    private const FILES = __DIR__ . '/../files/result/';

    private const REQUESTS = ['total_requests' => 100, 'requests_per_second' => 10.0, 'iterations' => 50];

    // The zeros of a cloud run whose numbers are missing: there is no "iterations" among them.
    private const NO_NUMBERS = ['total_requests' => 0, 'failed_requests' => 0, 'requests_per_second' => 0, 'max_latency_ms' => 0];

    private const LINK = 'https://volt-test.com/runs/1';

    /**
     * @return iterable<string, array{string}>
     */
    public static function recordedResults(): iterable
    {
        foreach (glob(self::FILES . 'printed/*.json') ?: [] as $file) {
            yield basename($file, '.json') => [substr($file, 0, -5)];
        }
    }

    #[DataProvider('recordedResults')]
    public function testTextOfARecordedResult(string $file): void
    {
        $result = Result::fromEngineOutput((string) file_get_contents($file . '.json'));

        $this->assertNotNull($result);
        $this->assertStringEqualsFile($file . '.txt', ResultText::of(basename($file) === 'many' ? 'Black Friday' : 'Checkout', $result));
    }

    // --- the first line ---

    public function testOnlyTheVerdictIsColored(): void
    {
        $passed = self::resultOf(['passed' => true, 'summary' => self::REQUESTS]);
        $failed = self::resultOf(['summary' => self::REQUESTS]);

        $this->assertStringStartsWith("Checkout: \e[1;32mPassed\e[0m\n  Requests ", ResultText::of('Checkout', $passed, colors: true));
        $this->assertStringStartsWith("Checkout: \e[1;31mFailed\e[0m\n  Why ", ResultText::of('Checkout', $failed, colors: true));
        foreach ([$passed, $failed] as $result) {
            $this->assertSame(2, substr_count(ResultText::of('Checkout', $result, colors: true), "\e"));
            $this->assertStringNotContainsString("\e", ResultText::of('Checkout', $result));
        }
    }

    public function testALongNameIsShortened(): void
    {
        $this->assertSame(str_repeat('n', 100) . ': Failed', self::lines([], str_repeat('n', 100))[0]);
        $this->assertSame(str_repeat('n', 100) . '...: Failed', self::lines([], str_repeat('n', 101))[0]);
    }

    // --- why the result is Failed ---

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function reasons(): array
    {
        $limit = ['scope' => 'test', 'expr' => 'error_rate < 1%', 'actual' => 20.0, 'unit' => '%', 'status' => 'failed', 'passed' => false];
        $atTheStop = ['actual' => 50.0] + $limit;
        $rps = ['expr' => 'rps > 9', 'actual' => 5.0, 'unit' => 'req/s'] + $limit;
        $ofScenario = ['scope' => 'scenario', 'scenario' => 'Buyer'] + $limit;
        $ofStep = ['scope' => 'step', 'step' => 'Pay'] + $ofScenario;

        return [
            'every request failed' => [['summary' => ['failed_requests' => 100] + self::REQUESTS], ['every request failed']],
            'no request finished' => [['summary' => ['interrupted_iterations' => 5]], ['no request finished']],
            'no request finished, and a limit without data' => [
                ['thresholds' => [['expr' => 'p95 < 1s', 'status' => 'no_data', 'actual' => null, 'unit' => 'ms'] + $limit]],
                ['no request finished', 'p95 < 1s (no data: nothing was measured)'],
            ],
            'a limit' => [['summary' => self::REQUESTS, 'thresholds' => [$limit]], ['error_rate < 1% (actual 20%)']],
            'none that the SDK knows' => [['summary' => self::REQUESTS], ['the engine gave no reason']],
            'stopped' => [['status' => 'stopped', 'summary' => self::REQUESTS], ['the test was stopped before its end']],
            'stopped, and a limit' => [
                ['status' => 'stopped', 'summary' => self::REQUESTS, 'thresholds' => [$limit]],
                ['the test was stopped before its end', 'error_rate < 1% (actual 20%)'],
            ],
            // The values are those of the moment of the stop, so the same limit doesn't come again.
            'stopped early by a limit' => [
                [
                    'status' => 'aborted', 'summary' => self::REQUESTS, 'thresholds' => [$limit, $rps, $ofScenario],
                    'abort_reason' => ['reason' => 'threshold', 'thresholds' => [$atTheStop]],
                ],
                ['stopped early by a limit: error_rate < 1% (actual 50%)', 'rps > 9 (actual 5 req/s)', 'Buyer: error_rate < 1% (actual 20%)'],
            ],
            'stopped early by two limits' => [
                [
                    'status' => 'aborted', 'summary' => self::REQUESTS, 'thresholds' => [$limit, $rps],
                    'abort_reason' => ['reason' => 'threshold', 'thresholds' => [$atTheStop, $rps]],
                ],
                ['stopped early by a limit: error_rate < 1% (actual 50%)', 'stopped early by a limit: rps > 9 (actual 5 req/s)'],
            ],
            // The same words on another scenario or step are another limit.
            'stopped early by the limit of a scenario' => [
                [
                    'status' => 'aborted', 'summary' => self::REQUESTS,
                    'thresholds' => [$ofScenario, ['scenario' => 'Visitor'] + $ofScenario, $limit, $ofStep],
                    'abort_reason' => ['reason' => 'threshold', 'thresholds' => [$ofScenario]],
                ],
                [
                    'stopped early by a limit: Buyer: error_rate < 1% (actual 20%)',
                    'Visitor: error_rate < 1% (actual 20%)', 'error_rate < 1% (actual 20%)', 'Buyer/Pay: error_rate < 1% (actual 20%)',
                ],
            ],
            'stopped early by the limit of a step' => [
                [
                    'status' => 'aborted', 'summary' => self::REQUESTS,
                    'thresholds' => [$ofStep, ['step' => 'Cart'] + $ofStep, $ofScenario],
                    'abort_reason' => ['reason' => 'threshold', 'thresholds' => [$ofStep]],
                ],
                [
                    'stopped early by a limit: Buyer/Pay: error_rate < 1% (actual 20%)',
                    'Buyer/Cart: error_rate < 1% (actual 20%)', 'Buyer: error_rate < 1% (actual 20%)',
                ],
            ],
            'stopped early for another reason' => [
                ['status' => 'aborted', 'summary' => self::REQUESTS, 'abort_reason' => ['reason' => 'time_limit']], ['stopped early: time_limit'],
            ],
            // What the cloud writes: it doesn't say which limit.
            'stopped early by a limit without a name' => [
                ['status' => 'aborted', 'summary' => self::REQUESTS, 'thresholds' => [$limit], 'abort_reason' => ['reason' => 'threshold', 'thresholds' => []]],
                ['stopped early by a limit', 'error_rate < 1% (actual 20%)'],
            ],
            'stopped early without a reason' => [['status' => 'aborted', 'summary' => self::REQUESTS], ['stopped early']],
            'status failed' => [['status' => 'failed', 'summary' => self::REQUESTS], ['the test ended with status "failed"']],
            'unknown status' => [['status' => "paused\n::error::", 'summary' => self::REQUESTS], ['the test ended with status "paused ::error::"']],
        ];
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $reasons
     */
    #[DataProvider('reasons')]
    public function testReasons(array $document, array $reasons): void
    {
        $this->assertSame($reasons, self::row('Why', $document));
    }

    public function testAPassedResultNeedsNoReason(): void
    {
        // Nothing that a newer engine may do makes the text contradict the verdict.
        foreach (['completed', 'stopped', 'paused'] as $status) {
            $document = ['passed' => true, 'status' => $status, 'summary' => ['failed_requests' => 100] + self::REQUESTS];

            $this->assertSame('Checkout: Passed', self::lines($document)[0]);
            $this->assertSame([], self::row('Why', $document));
        }
    }

    // --- a cloud run ---

    public function testACloudRunWithoutNumbersSaysSo(): void
    {
        $details = '  Details        ' . self::LINK;
        $noNumbers = '  Requests       no numbers from the cloud, see the link';
        $aborted = ['status' => 'aborted', 'abort_reason' => ['reason' => 'threshold', 'thresholds' => []], 'summary' => self::NO_NUMBERS];

        $this->assertSame(
            ['Checkout: Failed', '  Why            stopped early by a limit', $noNumbers, $details],
            self::cloudLines($aborted)
        );
        $this->assertSame(
            ['Checkout: Failed', '  Why            the engine gave no reason', $noNumbers, $details],
            self::cloudLines(['summary' => ['percentiles' => ['p50' => 0, 'max' => 0]] + self::NO_NUMBERS])
        );
    }

    public function testACloudRunWithoutRequestsStillHasNumbers(): void
    {
        $document = [
            'started_at' => '2026-12-29T00:00:00Z', 'ended_at' => '2026-12-29T00:00:30Z',
            'summary' => ['iterations' => 0] + self::NO_NUMBERS,
        ];

        $this->assertSame([
            'Checkout: Failed',
            '  Why            no request finished',
            '  Requests       0 in 30.0s (0.0 per second), 0 failed',
            '  Iterations     0 finished',
            '  Details        ' . self::LINK,
        ], self::cloudLines($document));

        $noTime = ['ended_at' => $document['started_at']] + $document;
        $this->assertContains('  Requests       0, 0 failed', self::cloudLines($noTime));
        $this->assertSame(['0 in 0.0ms (0.0 per second), 0 failed'], self::row('Requests', $noTime));
    }

    /**
     * @return array<string, array{string|null, float|int, string, string}> the end, the rate, and the text of a cloud and of a local run
     */
    public static function unrecordedNumbers(): array
    {
        return [
            'both known' => ['00:00:30', 3.3, '100 in 30.0s (3.3 per second), 2 failed (2%)', '100 in 30.0s (3.3 per second), 2 failed (2%)'],
            'no time' => ['00:00:00', 3.3, '100, 2 failed (2%)', '100 in 0.0ms (3.3 per second), 2 failed (2%)'],
            'no rate' => ['00:00:30', 0, '100 in 30.0s, 2 failed (2%)', '100 in 30.0s (0.0 per second), 2 failed (2%)'],
            'neither' => ['00:00:00', 0, '100, 2 failed (2%)', '100 in 0.0ms (0.0 per second), 2 failed (2%)'],
            'a time under 0.1ms' => ['00:00:00.00002', 3.3, '100 in 0.0ms (3.3 per second), 2 failed (2%)', '100 in 0.0ms (3.3 per second), 2 failed (2%)'],
            'a rate under 0.1' => ['00:00:30', 0.01, '100 in 30.0s (0.0 per second), 2 failed (2%)', '100 in 30.0s (0.0 per second), 2 failed (2%)'],
            'no end' => [null, 3.3, '100, 2 failed (2%)', '100, 2 failed (2%)'],
        ];
    }

    #[DataProvider('unrecordedNumbers')]
    public function testOnlyACloudRunLeavesOutANumberThatIsZero(?string $end, float|int $rate, string $cloud, string $local): void
    {
        $document = [
            'started_at' => '2026-12-29T00:00:00Z', 'ended_at' => $end === null ? '' : "2026-12-29T{$end}Z",
            'summary' => ['failed_requests' => 2, 'requests_per_second' => $rate] + self::REQUESTS,
        ];

        $this->assertContains('  Requests       ' . $cloud, self::cloudLines($document));
        $this->assertSame([$local], self::row('Requests', $document));
    }

    public function testUnknownIterationsOfACloudRunGetNoLine(): void
    {
        $summary = self::REQUESTS;
        unset($summary['iterations']);
        $document = ['passed' => true, 'summary' => ['percentiles' => ['p50' => 1, 'max' => 2]] + $summary];

        $this->assertSame([
            'Checkout: Passed',
            '  Requests       100, 0 failed',
            '  Response time  p50 1.0ms, max 2.0ms',
            '  Details        ' . self::LINK,
        ], self::cloudLines($document));
        // The engine of a local run always counts them.
        $this->assertSame(['Requests', 'Response time', 'Iterations'], self::labels($document));
    }

    public function testTheLinkIsCleanedAndNeverShortened(): void
    {
        $long = self::LINK . '?' . str_repeat('x', 400);

        $this->assertSame('  Details        ' . $long, self::cloudLines([], $long)[4]);
        $this->assertSame('  Details        https://a.test/  ::error::x [2J', self::cloudLines([], "https://a.test/\r\n::error::x\e[2J")[4]);
    }

    public function testOnlyACloudRunHasALink(): void
    {
        $this->assertNotContains('Details', self::labels(['summary' => self::REQUESTS]));
    }

    // --- the lists ---

    public function testLongListsSayHowManyMoreThereAre(): void
    {
        $checks = static fn (int $count, string $onFail): array => array_map(
            static fn (int $i): array => ['name' => "c{$i}", 'on_fail' => $onFail, 'passes' => 1, 'fails' => 1, 'rate' => 50],
            range(1, $count)
        );
        $errors = static fn (int $count): array => array_map(
            static fn (int $i): array => ['message' => "[S] GET http://shop.test/{$i}: http_500", 'count' => 10 - $i],
            range(1, $count)
        );
        $line = static fn (int $i): string => "check \"c{$i}\" failed 1 of 2 (50% passed)";
        $error = static fn (int $i): string => (10 - $i) . "x [S] GET http://shop.test/{$i}: http_500";
        $row = static fn (string $label, string $key, array $list): array => self::row($label, ['summary' => self::REQUESTS, $key => $list]);

        $this->assertSame(array_map($line, range(1, 5)), $row('Why', 'checks', $checks(5, 'fail')));
        $this->assertSame([...array_map($line, range(1, 4)), '... and 2 more'], $row('Why', 'checks', $checks(6, 'fail')));
        $this->assertSame(array_map($line, range(1, 3)), $row('Only counted', 'checks', $checks(3, 'record')));
        $this->assertSame([$line(1), $line(2), '... and 2 more'], $row('Only counted', 'checks', $checks(4, 'record')));
        $this->assertSame(array_map($error, range(1, 3)), $row('Errors', 'errors', $errors(3)));
        $this->assertSame([$error(1), $error(2), '... and 7 more'], $row('Errors', 'errors', $errors(9)));

        $longest = self::lines([
            'summary' => ['percentiles' => ['p50' => 1, 'p95' => 1, 'max' => 1]] + self::REQUESTS,
            'checks' => [...$checks(9, 'fail'), ...$checks(9, 'record')],
            'errors' => $errors(9),
        ]);
        $this->assertCount(15, $longest);
    }

    public function testOnlyWhatNeedsAttentionGetsALine(): void
    {
        $check = ['name' => 'c', 'on_fail' => 'record', 'passes' => 2, 'fails' => 0, 'rate' => 100];

        $this->assertSame(['Requests', 'Iterations'], self::labels(['passed' => true, 'summary' => self::REQUESTS, 'checks' => [$check]]));
        // Allowed errors are shown for a Passed result too.
        $this->assertSame(['Errors', 'Only counted', 'Requests', 'Iterations'], self::labels([
            'passed' => true, 'summary' => self::REQUESTS, 'checks' => [['fails' => 1] + $check], 'errors' => [['message' => 'x', 'count' => 1]],
        ]));
    }

    // --- the error lines ---

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function errorTexts(): iterable
    {
        $texts = json_decode((string) file_get_contents(self::FILES . 'error-texts.json'), true);
        self::assertIsArray($texts);
        foreach ($texts as $name => $text) {
            self::assertIsArray($text);
            self::assertIsString($text['engine'] ?? null);
            self::assertIsString($text['printed'] ?? null);
            yield (string) $name => [$text['engine'], $text['printed']];
        }
    }

    #[DataProvider('errorTexts')]
    public function testErrorLineKeepsTheReasonAndNoSecret(string $engine, string $printed): void
    {
        $this->assertSame('3x ' . $printed, self::errorLine($engine, 3));
        // User names, passwords, the parts of the query and the fragment, and the values the test got as env.
        foreach (['s3cret', 'pw', '2026', '4711', 'tok3n', 'b3hind', 'fr4g', 'lsecret', 'envuser'] as $secret) {
            $this->assertStringNotContainsString($secret, $printed);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function moreErrorTexts(): array
    {
        return [
            'step name with #' => ['[Page #2] GET http://a.test/x?t=1: http_500', '[Page #2] GET http://a.test/x?...: http_500'],
            'step name with ?' => ['[Paid?] GET http://a.test/x: http_500', '[Paid?] GET http://a.test/x: http_500'],
            'step name with ": "' => ['[Auth: Login] POST http://a.test/x?t=1: http_500', '[Auth: Login] POST http://a.test/x?...: http_500'],
            'step name with "] "' => ['[a] b] GET http://a.test/x?t=1: http_500', '[a] b] GET http://a.test/x?...: http_500'],
            'step name with # and no address' => [
                '[Page #2] failed to process response: response_timeout (response not read within 1s, http_timeout)',
                '[Page #2] failed to process response: response_timeout (response not read within 1s, http_timeout)',
            ],
            // The last place that fits: an address in a check's name can't bring back the query.
            'the start of a reason in the query' => [
                '[S] GET http://a.test/x?t=1: http_500: check failed: a: http_500: check failed: b',
                '[S] GET http://a.test/x?...: http_500: check failed: b',
            ],
            'address that the engine can\'t read' => [
                '[S] failed to prepare request: failed to create request: GET http://a.test/%zz?t=1: invalid URL escape "%zz"',
                '[S] failed to prepare request: failed to create request: GET http://a.test/%zz?...: invalid URL escape "%zz"',
            ],
            'text of another form with an address' => ['no answer from http://u:p@a.test/x?t=1', 'no answer from http://a.test/x?...'],
            'text of another form with a line break' => ["no answer\nfrom http://u:p@a.test/x", 'no answer from http://a.test/x'],
            'text of another form with two addresses' => ['http://a.test/x sent us to http://u:p@b.test/', 'http://...'],
            'text of another form' => ['Is it on? #1', 'Is it on? #1'],
        ];
    }

    #[DataProvider('moreErrorTexts')]
    public function testErrorLineOfOtherTexts(string $engine, string $printed): void
    {
        $this->assertSame('1x ' . $printed, self::errorLine($engine));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function addresses(): array
    {
        $rows = [
            'http://shop.test/pay?t=SEC' => 'http://shop.test/pay?...',
            'http://shop.test/pay#SEC' => 'http://shop.test/pay#...',
            '${env.SHOP}/pay?t=SEC' => '${env.SHOP}/pay?...',
            '/relative?x=SEC' => '/relative?...',
            // A user name, with or without a password.
            'http://u:SEC@h/pay' => 'http://h/pay',
            'http://SEC@h/pay' => 'http://h/pay',
            'http://u:p@SEC@h/p' => 'http://h/p',
            'http://u:S:EC@h/p' => 'http://h/p',
            'http://u:S%EC@h/p' => 'http://h/p',
            'http://u:${env.PASS}@h/p' => 'http://h/p',
            'http://u:SEC@[::1]:80/p' => 'http://[::1]:80/p',
            // Nobody can tell where these passwords end.
            'http://u:S/EC@h/p' => 'http://...',
            'http://u:S?EC@h/p' => 'http://...',
            'http://u:S#EC@h/p' => 'http://...',
            'http://u:/SEC@h/p' => 'http://...',
            'http://u:12/SEC@h/p' => 'http://...',
            'http://u:12?SEC@h/p' => 'http://...',
            'http://u:12#SEC@h/p' => 'http://...',
            'http://u:p@S/EC@h/p' => 'http://...',
            'http://u:p@SEC?1@h/p' => 'http://...',
            'http://u:p@S#EC@h/p' => 'http://...',
            'http://us/er:SEC@h/p' => 'http://...',
            'http://u:S/EC@[::1]:80/p' => 'http://...',
            // No password, but it looks like the ones above.
            'http://localhost:8000/@anna' => 'http://...',
            'http://h/to/http://u:SEC@h2/' => 'http://...',
            // These stay.
            'http://h' => 'http://h',
            'http://h:80' => 'http://h:80',
            'http://h/a:b' => 'http://h/a:b',
            // Without an "@" there is no password, so a mistake in the port can be seen.
            'http://localhost:800O/x' => 'http://localhost:800O/x',
            'http://localhost:8000?page=2' => 'http://localhost:8000?...',
            'http://[::1]:80/p?a=1' => 'http://[::1]:80/p?...',
            'http://${env.HOST}/a' => 'http://${env.HOST}/a',
            'http://${env.HOST}:${env.PORT}/a?b' => 'http://${env.HOST}:${env.PORT}/a?...',
            'http://localhost:8000/search?email=a@b.c' => 'http://localhost:8000/search?...',
            'https://medium.com/@anna/x' => 'https://medium.com/@anna/x',
            'https://api.test/users/a@b.c?x=1' => 'https://api.test/users/a@b.c?...',
            // Two that can't be told from the search and the users above, so a part of them shows.
            'http://u:12/S?EC@h/p' => 'http://u:12/S?...',
            'http://to/ken@h/p' => 'http://to/ken@h/p',
        ];

        return array_combine(array_keys($rows), array_map(null, array_keys($rows), array_values($rows)));
    }

    /**
     * The same rule for every text, whether the engine could read the address or not.
     */
    #[DataProvider('addresses')]
    public function testAddressIsPrintedWithoutItsSecrets(string $address, string $printed): void
    {
        foreach (['GET', 'failed to prepare request: GET', 'failed to prepare request: failed to create request: GET'] as $start) {
            $this->assertSame("1x [S] {$start} {$printed}: connection refused", self::errorLine("[S] {$start} {$address}: connection refused"));
        }
        $this->assertStringNotContainsString('SEC', $printed);
    }

    public function testErrorsThatReadTheSameAreCountedTogether(): void
    {
        $error = static fn (string $message, int $count): array => ['type' => 'unused', 'message' => $message, 'count' => $count];

        $this->assertSame([
            '9x [Pay] GET http://a.test/pay?...: http_500',
            '6x [Home] GET http://a.test/: http_500',
            '1x http_502',
        ], self::row('Errors', ['summary' => self::REQUESTS, 'errors' => [
            $error('[Home] GET http://a.test/: http_500', 6),
            $error('[Pay] GET http://a.test/pay?id=1: http_500', 5),
            $error('[Pay] GET http://a.test/pay?id=2: http_500', 4),
            // Only the type is there.
            ['type' => 'http_502', 'count' => 1],
        ]]));
    }

    public function testALongAddressIsShortenedAndItsReasonStays(): void
    {
        $address = 'http://shop.test/' . str_repeat('p', 300);
        $reason = 'response_timeout (no response within 30s, http_timeout)';

        $this->assertSame('1x [Pay] GET ' . substr($address, 0, 100) . "...: {$reason}", self::errorLine("[Pay] GET {$address}: {$reason}"));

        // With a long step name the address gives way first.
        $step = str_repeat('s', 80);
        $line = self::errorLine("[{$step}] GET {$address}: {$reason}", 123456);
        $this->assertMatchesRegularExpression('~^123456x \[s{80}] GET http://shop\.test/p{10,}\.\.\.: ' . preg_quote($reason, '~') . '$~', $line);
        $this->assertLessThanOrEqual(203, strlen($line));

        // But enough of it stays to name the server.
        $step = str_repeat('s', 95);
        $this->assertSame("1x [{$step}] GET http://shop.test/" . str_repeat('p', 13) . "...: {$reason}", self::errorLine("[{$step}] GET {$address}: {$reason}"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function hugeAddresses(): array
    {
        return [
            'query' => ['http://u:SEC@h/?q=' . str_repeat('a: b?', 200_000), 'http://h/?...'],
            'colons in the password' => ['http://u:SEC' . str_repeat(':', 200_000) . '@h/', 'http://h/'],
            'many @' => ['http://u:SEC' . str_repeat('@', 200_000) . 'h/@', 'http://...'],
            'colons and no @' => ['http://h/' . str_repeat(':', 200_000) . '?SEC', 'http://h/' . str_repeat(':', 91) . '...'],
            'many addresses' => [str_repeat('http://u:SEC@h', 100_000), 'http://...'],
            'no port and no @' => ['http://h:' . str_repeat('x', 1_000_000), 'http://h:' . str_repeat('x', 91) . '...'],
            'digits' => ['http://u:' . str_repeat('1', 1_000_000) . '?SEC@h/', 'http://...'],
            'variables without an end' => ['http://u:' . str_repeat('${', 200_000) . '?SEC@h/', 'http://...'],
        ];
    }

    #[DataProvider('hugeAddresses')]
    public function testAHugeAddressIsNoProblem(string $address, string $printed): void
    {
        $this->assertSame("1x [Pay] GET {$printed}: connection refused", self::errorLine("[Pay] GET {$address}: connection refused"));
    }

    // --- every line ---

    public function testNoLineIsLong(): void
    {
        $long = str_repeat('é', 400);
        $lines = self::lines([
            'summary' => self::REQUESTS,
            'thresholds' => [['scope' => 'scenario', 'scenario' => $long, 'expr' => 'p95 < 1s', 'actual' => 2000, 'unit' => 'ms', 'passed' => false]],
            'checks' => [
                ['name' => $long, 'on_fail' => 'fail', 'fails' => 7, 'rate' => 0],
                ['name' => $long, 'on_fail' => 'record', 'fails' => 8, 'rate' => 0],
            ],
            'errors' => [['message' => "[{$long}] GET http://a.test/{$long}: http_500: check failed: {$long}", 'count' => 9]],
        ], $long);

        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(220, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'), 'A character was cut in two: ' . $line);
        }
        // The numbers stand at the end of a line, so they stay.
        $this->assertStringEndsWith('é: p95 < 1s (actual 2s)', $lines[1]);
        $this->assertStringEndsWith('é" failed 7 of 7 (0% passed)', $lines[2]);
        $this->assertStringEndsWith('é" failed 8 of 8 (0% passed)', $lines[4]);
    }

    public function testNamesCannotStartALineOrSendATerminalCode(): void
    {
        $name = "a\r\n::error::b\e[2J\u{2028}c";
        $clean = 'a  ::error::b [2J c';
        $lines = self::lines([
            'summary' => self::REQUESTS,
            'thresholds' => [['scope' => 'scenario', 'scenario' => $name, 'expr' => 'p95 < 1s', 'passed' => false]],
            'checks' => [['name' => $name, 'scope' => ['scenario' => $name, 'step' => $name], 'on_fail' => 'record', 'fails' => 1, 'rate' => 0]],
            'errors' => [['message' => "[{$name}] GET http://a.test/{$name}: {$name}", 'count' => 1]],
        ], $name);

        $this->assertSame([
            "{$clean}: Failed",
            "  Why            {$clean}: p95 < 1s (actual unknown)",
            "  Errors         1x [{$clean}] GET http://a.test/{$clean}: {$clean}",
            "  Only counted   {$clean}/{$clean}: check \"{$clean}\" failed 1 of 1 (0% passed)",
            '  Requests       100, 0 failed',
            '  Iterations     50 finished',
        ], $lines);
    }

    // --- the numbers ---

    /**
     * @return array<string, array{int, int, string}>
     */
    public static function failedShares(): array
    {
        return [
            'none' => [0, 100, '100, 0 failed'],
            'one of many' => [1, 1_000_000, '1000000, 1 failed (under 0.01%)'],
            'the smallest that has a number' => [1, 10_000, '10000, 1 failed (0.01%)'],
            'rounded' => [29, 462, '462, 29 failed (6.28%)'],
            'half' => [50, 100, '100, 50 failed (50%)'],
            'all but one of many' => [99_999, 100_000, '100000, 99999 failed (99.99%)'],
            'all' => [100, 100, '100, 100 failed (100%)'],
            'more than all' => [3, 0, '0, 3 failed (100%)'],
        ];
    }

    #[DataProvider('failedShares')]
    public function testFailedShareIsNeverRoundedToNothingOrAll(int $failed, int $requests, string $text): void
    {
        // Worked out from the counts, so a missing error_rate changes nothing.
        $this->assertSame([$text], self::row('Requests', ['summary' => ['total_requests' => $requests, 'failed_requests' => $failed]]));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function lengths(): array
    {
        return [
            'under a second' => ['00:00:00.0215', '22ms'],
            'just under a second' => ['00:00:00.97', '1.0s'],
            'seconds' => ['00:00:03.24', '3.2s'],
            'just under a minute' => ['00:00:59.96', '1m 00s'],
            'minutes' => ['00:05:02.6', '5m 03s'],
            'an hour' => ['01:01:05', '61m 05s'],
            'unknown' => ['none', null],
        ];
    }

    #[DataProvider('lengths')]
    public function testLengthOfTheTest(string $end, ?string $text): void
    {
        $document = ['started_at' => '2026-12-29T00:00:00Z', 'ended_at' => "2026-12-29T{$end}Z", 'summary' => ['requests_per_second' => 83.249] + self::REQUESTS];

        $this->assertSame([$text === null ? '100, 0 failed' : "100 in {$text} (83.2 per second), 0 failed"], self::row('Requests', $document));
    }

    /**
     * @return array<string, array{array<string, float|int>, list<string>}>
     */
    public static function responseTimes(): array
    {
        return [
            'milliseconds' => [['p50' => 0.12, 'p95' => 9.94, 'max' => 10.6], ['p50 0.1ms, p95 9.9ms, max 11ms']],
            'seconds' => [['p50' => 999.4, 'p95' => 999.6, 'max' => 30062.1], ['p50 999ms, p95 1.00s, max 30.06s']],
            // From a histogram, so a percentile can be a little over the exact maximum.
            'nothing above the maximum' => [['p50' => 31.9, 'p95' => 31.9, 'max' => 30.2], ['p50 30ms, p95 30ms, max 30ms']],
            'no maximum' => [['p50' => 1, 'p95' => 2], ['p50 1.0ms, p95 2.0ms']],
            'only a maximum' => [['max' => 3], ['max 3.0ms']],
            'nothing measured' => [[], []],
        ];
    }

    /**
     * @param array<string, float|int> $percentiles
     * @param list<string> $text
     */
    #[DataProvider('responseTimes')]
    public function testResponseTimes(array $percentiles, array $text): void
    {
        $this->assertSame($text, self::row('Response time', ['summary' => ['percentiles' => $percentiles] + self::REQUESTS]));
    }

    public function testNumbersDoNotDependOnThePrecisionSetting(): void
    {
        $previous = ini_set('precision', '17');

        try {
            $this->assertSame(['462, 29 failed (6.28%)'], self::row('Requests', ['summary' => ['total_requests' => 462, 'failed_requests' => 29]]));
        } finally {
            ini_set('precision', (string) $previous);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function oddDocuments(): array
    {
        return [
            'only what a result needs' => ['{"passed":false,"status":"completed"}'],
            'empty status' => ['{"passed":false,"status":""}'],
            'wrong types' => ['{"passed":false,"status":"aborted","summary":[1],"errors":{"a":1},"checks":[{}],"thresholds":[{}],"abort_reason":{"thresholds":[{}]}}'],
            'huge and negative numbers' => ['{"passed":false,"status":"completed","summary":{"total_requests":-1,"failed_requests":9223372036854775807,'
                . '"requests_per_second":1e308,"percentiles":{"p50":-1,"p95":1e300,"max":9e12}},"started_at":"0001-01-01T00:00:00Z","ended_at":"9999-01-01T00:00:00Z"}'],
            'fewer than no requests' => ['{"passed":false,"status":"completed","summary":{"total_requests":0,"failed_requests":-1}}'],
            'empty texts' => ['{"passed":true,"status":"completed","errors":[{}],"checks":[{"fails":1,"on_fail":"record"}]}'],
        ];
    }

    #[DataProvider('oddDocuments')]
    public function testAnOddDocumentStillGivesAText(string $document): void
    {
        $result = Result::fromEngineOutput($document . "\n");
        $this->assertNotNull($result);

        $text = ResultText::of('', $result);

        $this->assertStringStartsWith($result->passed() ? ': Passed' : ": Failed\n  Why   ", $text);
        $this->assertStringEndsWith(" finished\n", $text);
    }

    // --- helpers ---

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private static function cloudLines(array $document, string $link = self::LINK): array
    {
        return explode("\n", rtrim(ResultText::of('Checkout', self::resultOf($document + ['summary' => self::REQUESTS]), link: $link), "\n"));
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private static function labels(array $document): array
    {
        return array_values(array_filter(array_map(
            static fn (string $line): string => trim(substr($line, 0, 17)),
            array_slice(self::lines($document), 1)
        )));
    }

    private static function errorLine(string $message, int $count = 1): string
    {
        $lines = self::row('Errors', ['summary' => self::REQUESTS, 'errors' => [['message' => $message, 'count' => $count]]]);
        self::assertCount(1, $lines);

        return $lines[0];
    }

    /**
     * The texts next to $label, one per line.
     *
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private static function row(string $label, array $document): array
    {
        $texts = [];
        $current = null;
        foreach (array_slice(self::lines($document), 1) as $line) {
            $name = trim(substr($line, 2, 15));
            $current = $name === '' ? $current : $name;
            if ($current === $label) {
                $texts[] = substr($line, 17);
            }
        }

        return $texts;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    private static function lines(array $document, string $name = 'Checkout'): array
    {
        $text = ResultText::of($name, self::resultOf($document));
        self::assertStringEndsWith("\n", $text);

        return explode("\n", substr($text, 0, -1));
    }

    /**
     * @param array<string, mixed> $document
     */
    private static function resultOf(array $document): Result
    {
        $result = Result::fromEngineOutput(json_encode($document + ['passed' => false, 'status' => 'completed'], JSON_THROW_ON_ERROR) . "\n");
        self::assertNotNull($result);

        return $result;
    }
}
