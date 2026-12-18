<?php

namespace VoltTest;

use VoltTest\Checks\Blank;
use VoltTest\Checks\Check;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\InvalidJsonPathException;
use VoltTest\Exceptions\InvalidRegexException;
use VoltTest\Exceptions\InvalidRequestValidationException;
use VoltTest\Exceptions\InvalidStepException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Extractors\CookieExtractor;
use VoltTest\Extractors\Extractor;
use VoltTest\Extractors\HeaderExtractor;
use VoltTest\Extractors\HtmlExtractor;
use VoltTest\Extractors\JsonExtractor;
use VoltTest\Extractors\RegexExtractor;

class Step
{
    /**
     * How many levels deep a json() body can be. Without a limit, a body that contains itself
     * would run until PHP is out of memory. Must stay well under json_encode()'s limit of 512.
     */
    private const MAX_JSON_DEPTH = 64;

    private string $name;

    private Request $request;

    private array $extracts = [];

    /** @var list<Check> */
    private array $checks = [];

    // Null means none; the scenario's think time applies.
    private ?string $thinkTime = null;

    public function __construct(string $name)
    {
        if (empty($name)) {
            throw new InvalidStepException('Step name cannot be empty');
        }
        $this->name = $name;
        $this->request = new Request($name);
    }

    /**
     * Sends a GET request. A later verb replaces the method and the URL.
     *
     * Example: $step->get('/products?page=2')
     *
     * @param string $url An absolute http(s) URL, a URL starting with ${...}, or a path starting
     *                    with '/' that is appended to the base URL set with VoltTest::target().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted, or json(), form() or
     *                                           body() was already called (a GET request has no body)
     * @throws ConfigException when called with more than the URL
     */
    public function get(string $url): self
    {
        return $this->verb('GET', $url, func_num_args());
    }

    /**
     * Sends a POST request. Set the body with json(), form() or body().
     *
     * Example: $step->post('/login')->json(['email' => '${email}'])
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted
     * @throws ConfigException when called with more than the URL
     */
    public function post(string $url): self
    {
        return $this->verb('POST', $url, func_num_args());
    }

    /**
     * Sends a PUT request. Set the body with json(), form() or body().
     *
     * Example: $step->put('/items/1')->json(['name' => 'Lamp'])
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted
     * @throws ConfigException when called with more than the URL
     */
    public function put(string $url): self
    {
        return $this->verb('PUT', $url, func_num_args());
    }

    /**
     * Sends a PATCH request. Set the body with json(), form() or body().
     *
     * Example: $step->patch('/items/1')->json(['qty' => 2])
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted
     * @throws ConfigException when called with more than the URL
     */
    public function patch(string $url): self
    {
        return $this->verb('PATCH', $url, func_num_args());
    }

    /**
     * Sends a DELETE request. A body is optional.
     *
     * Example: $step->delete('/items/${item_id}')
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted
     * @throws ConfigException when called with more than the URL
     */
    public function delete(string $url): self
    {
        return $this->verb('DELETE', $url, func_num_args());
    }

    /**
     * Sends a HEAD request, which has no body.
     *
     * Example: $step->head('/health')
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted, or json(), form() or
     *                                           body() was already called
     * @throws ConfigException when called with more than the URL
     */
    public function head(string $url): self
    {
        return $this->verb('HEAD', $url, func_num_args());
    }

    /**
     * Sends an OPTIONS request, which has no body.
     *
     * Example: $step->options('/items')
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted, or json(), form() or
     *                                           body() was already called
     * @throws ConfigException when called with more than the URL
     */
    public function options(string $url): self
    {
        return $this->verb('OPTIONS', $url, func_num_args());
    }

    /**
     * Sends a JSON body. An array is written into the test as JSON, so numbers, true/false, null
     * and nested arrays keep their type; a string is sent exactly as written. The Content-Type is
     * application/json unless header() sets one. A later json(), form() or body() replaces it.
     *
     * An empty PHP array is written as [], so use (object) [] for an empty JSON object inside the
     * body, and json('{}') for an empty object body. A string value that is exactly one reference,
     * such as '${qty}', is sent with the type of its value.
     *
     * Example: $step->post('/cart')->json(['sku' => 'A-1', 'qty' => 2, 'price' => 19.9, 'gift' => false])
     * Example: $step->post('/cart')->json('{"sku":"A-1","qty":${qty}}')
     *
     * @param array<array-key, mixed>|string $body Values are strings, ints, floats, true/false,
     *                                             null, arrays or \stdClass objects.
     *
     * @throws ConfigException when a value is NAN, INF, another kind of object, or not valid UTF-8,
     *                         or the body nests more than 64 levels or contains itself
     * @throws InvalidRequestValidationException on a GET, HEAD or OPTIONS step
     */
    public function json(array|string $body): self
    {
        if (is_string($body)) {
            $this->request->setRawBody($body, 'application/json');

            return $this;
        }
        $this->checkJsonValue($body, 'body');

        try {
            DefinitionJson::encode($body);
        } catch (\JsonException $e) {
            throw new ConfigException($this->prefix() . 'json() body can\'t be written as JSON: ' . $e->getMessage(), 0, $e);
        }
        $this->request->setJsonBody($body);

        return $this;
    }

    /**
     * Sends a form body (application/x-www-form-urlencoded unless header() sets a Content-Type).
     * Values are written as given, ints as strings, and URL-encoded during the run, after any
     * ${...} reference is replaced. A later json(), form() or body() replaces it.
     *
     * Example: $step->post('/cart')->form(['product_id' => '42', 'qty' => 2, 'email' => '${email}'])
     *
     * @param array<array-key, mixed> $fields Field names to string or int values.
     *
     * @throws ConfigException when a value is not a string or an int
     * @throws InvalidRequestValidationException on a GET, HEAD or OPTIONS step
     */
    public function form(array $fields): self
    {
        $written = [];
        foreach ($fields as $name => $value) {
            if (! is_string($value) && ! is_int($value)) {
                throw new ConfigException($this->prefix() . sprintf(
                    "form() field '%s' must be a string or an int, got %s",
                    $name,
                    get_debug_type($value)
                ));
            }
            $written[(string) $name] = (string) $value;
        }
        $this->request->setFormBody($written);

        return $this;
    }

    /**
     * Sends the string exactly as written, after any ${...} reference is replaced, with this
     * Content-Type unless header() sets one. A later json(), form() or body() replaces it.
     *
     * Example: $step->put('/import')->body('<order id="1"/>', contentType: 'application/xml')
     *
     * @throws InvalidRequestValidationException on a GET, HEAD or OPTIONS step, or when the content
     *                                           type is blank or has a line break
     */
    public function body(string $body, string $contentType): self
    {
        $this->request->setRawBody($body, $contentType);

        return $this;
    }

    /**
     * Sets a request header, replacing one with the same name in any case. A Content-Type set here
     * wins over the one json(), form() or body() sends, in either call order.
     *
     * Example: $step->header('X-Request-Id', '${uuid}')
     *
     * @throws InvalidRequestValidationException when the name is not a header name or the value has a line break
     */
    public function header(string $name, string $value): self
    {
        $this->request->addHeader($name, $value);

        return $this;
    }

    /**
     * Sets the Authorization header to 'Bearer <token>'. ${env.NAME} reads the environment
     * variable VOLT_TEST_ENV_NAME during the run.
     *
     * Example: $step->bearer('${env.API_TOKEN}') or $step->bearer('${token}')
     *
     * @throws InvalidRequestValidationException when the token has a line break
     */
    public function bearer(string $token): self
    {
        $this->request->addHeader('Authorization', 'Bearer ' . $token);

        return $this;
    }

    /**
     * Sets the Authorization header to HTTP Basic auth for this user and password. The values must
     * be written out: to read them during the run, put the base64 of user:password in an
     * environment variable and use header('Authorization', 'Basic ${env.BASIC_AUTH}').
     *
     * Example: $step->basicAuth('admin', 'secret')
     *
     * @throws ConfigException when either value contains ${, or the user contains ':'
     */
    public function basicAuth(string $user, string $password): self
    {
        if (str_contains($user, '${') || str_contains($password, '${')) {
            throw new ConfigException($this->prefix() . 'basicAuth() can\'t take a ${...} value, because the SDK encodes the '
                . 'credentials before the run. Put the base64 of user:password in the environment variable '
                . 'VOLT_TEST_ENV_BASIC_AUTH and use header(\'Authorization\', \'Basic ${env.BASIC_AUTH}\') instead');
        }
        if (str_contains($user, ':')) {
            throw new ConfigException($this->prefix() . "basicAuth() user must not contain ':', which separates it from the password");
        }
        $this->request->addHeader('Authorization', 'Basic ' . base64_encode($user . ':' . $password));

        return $this;
    }

    public function extractFromCookie(string $variableName, string $selector): self
    {
        $cookieExtractor = new CookieExtractor($variableName, $selector);
        if (! $cookieExtractor->validate()) {
            throw new VoltTestException(
                sprintf(
                    'Invalid regex pattern provided: "%s". Step: "%s". Variable: "%s".',
                    $selector,
                    $this->name,
                    $variableName
                )
            );
        }
        $this->extracts[] = $cookieExtractor;

        return $this;
    }

    /*
     * Extracts a value from the response header
     * @param string $variableName The name of the variable to store the extracted value
     * @param string $selector The regex pattern to use to extract the value
     * @return self
     * @throws VoltTestException
     * */
    public function extractFromHeader(string $variableName, string $selector): self
    {
        $headerExtractor = new HeaderExtractor($variableName, $selector);
        if (! $headerExtractor->validate()) {
            throw new VoltTestException(
                sprintf(
                    'Invalid regex pattern provided: "%s". Step: "%s". Variable: "%s".',
                    $selector,
                    $this->name,
                    $variableName
                )
            );
        }
        $this->extracts[] = $headerExtractor;

        return $this;
    }

    /**
     * Extracts a value from the response json body
     * @param string $variableName The name of the variable to store the extracted value
     * @param string $jsonPath The json path to use to extract the value
     * @return self
     * @throws InvalidJsonPathException
     */
    public function extractFromJson(string $variableName, string $jsonPath): self
    {
        $jsonExtractor = new JsonExtractor($variableName, $jsonPath);
        $jsonExtractor->validate();
        $this->extracts[] = $jsonExtractor;

        return $this;
    }

    /**
     * Extracts a value using a regex pattern
     * @param string $variableName The name of the variable to store the extracted value
     * @param string $selector The regex pattern to use to extract the value
     * @return self
     * @throws InvalidRegexException
     */
    public function extractFromRegex(string $variableName, string $selector): self
    {
        $regexExtractor = new RegexExtractor($variableName, $selector);
        if (! $regexExtractor->validate()) {
            throw new InvalidRegexException('Invalid regex selector or variable name');
        }
        $this->extracts[] = $regexExtractor;

        return $this;
    }

    public function extractFromHtml(string $variableName, string $selector, ?string $attribute = null): self
    {
        $htmlExtractor = new HtmlExtractor($variableName, $selector, $attribute);
        $this->extracts[] = $htmlExtractor;

        return $this;
    }

    /**
     * Checks that the response status is one of $codes. A failed status check fails the run
     * unless onFail: says otherwise. With OnFail::Record it is only counted, and it does not
     * change which responses count as failed requests.
     *
     * Leave name: out to use the derived label, such as "status in [200,201]". It must be unique
     * in the step.
     *
     * Example: $step->checkStatus(200)
     * Example: $step->checkStatus([200, 201], name: 'created', onFail: OnFail::Abort)
     *
     * @param int|array<array-key, mixed> $codes One HTTP status code from 100 to 599, or a non-empty list of them.
     *
     * @throws ConfigException naming the step when a code is not an int from 100 to 599, the list
     *                         is empty, name: is blank or not valid UTF-8, or the label is already
     *                         used by another check in the step
     */
    public function checkStatus(int|array $codes, ?string $name = null, OnFail $onFail = OnFail::Fail): self
    {
        return $this->addCheck('checkStatus', new Check('status', null, 'in', $this->statusCodes('checkStatus', $codes), $name, $onFail));
    }

    /**
     * Checks that the response status is none of $codes. A failed status check fails the run
     * unless onFail: says otherwise. With OnFail::Record it is only counted, and it does not
     * change which responses count as failed requests.
     *
     * Leave name: out to use the derived label, such as "status not_in [500]". It must be unique
     * in the step.
     *
     * Example: $step->checkStatusNot([500, 502, 503])
     *
     * @param int|array<array-key, mixed> $codes One HTTP status code from 100 to 599, or a non-empty list of them.
     *
     * @throws ConfigException naming the step when a code is not an int from 100 to 599, the list
     *                         is empty, name: is blank or not valid UTF-8, or the label is already
     *                         used by another check in the step
     */
    public function checkStatusNot(int|array $codes, ?string $name = null, OnFail $onFail = OnFail::Fail): self
    {
        return $this->addCheck('checkStatusNot', new Check('status', null, 'not_in', $this->statusCodes('checkStatusNot', $codes), $name, $onFail));
    }

    /**
     * Checks that the response status is from $low to $high, both included. A failed status check
     * fails the run unless onFail: says otherwise. With OnFail::Record it is only counted, and it
     * does not change which responses count as failed requests.
     *
     * Leave name: out to use the derived label, such as "status between [200,299]". It must be
     * unique in the step.
     *
     * Example: $step->checkStatusBetween(200, 299)
     *
     * @param int $low An HTTP status code from 100 to 599.
     * @param int $high An HTTP status code from $low to 599.
     *
     * @throws ConfigException naming the step when a code is not from 100 to 599, $low is above
     *                         $high, name: is blank or not valid UTF-8, or the label is already
     *                         used by another check in the step
     */
    public function checkStatusBetween(int $low, int $high, ?string $name = null, OnFail $onFail = OnFail::Fail): self
    {
        [$low, $high] = $this->statusCodes('checkStatusBetween', [$low, $high]);
        if ($low > $high) {
            throw new ConfigException($this->prefix() . sprintf('checkStatusBetween() needs low <= high, got %d and %d', $low, $high));
        }

        return $this->addCheck('checkStatusBetween', new Check('status', null, 'between', [$low, $high], $name, $onFail));
    }

    /**
     * Checks that the response status is $expected. A failed status check fails the run.
     *
     * Example: $step->validateStatus('ok', 200)
     *
     * @param string $name the check's label in the results; blank means "status in [<code>]"
     *
     * @throws ConfigException when $expected is not from 100 to 599, or the step already has a
     *                         check with the same label
     */
    public function validateStatus(string $name, int $expected): self
    {
        if ($expected < 100 || $expected > 599) {
            throw new ConfigException(sprintf(
                'validateStatus() takes an HTTP status code from 100 to 599, got %d (step "%s")',
                $expected,
                $this->name
            ));
        }

        // Unlike checkStatus(), a blank or invalid UTF-8 name means no name here, and the messages differ.
        $check = new Check('status', null, 'in', [$expected], Blank::is($name) ? null : $name);
        foreach ($this->checks as $existing) {
            if ($existing->label() === $check->label()) {
                throw new ConfigException(sprintf(
                    'Step "%s" already has a status check labelled "%s"; give each validateStatus() in a step its own name',
                    $this->name,
                    $check->label()
                ));
            }
        }
        $this->checks[] = $check;

        return $this;
    }

    /**
     * Sets the pause after this step, as Scenario::thinkTime() does for every step: a duration, or
     * a range 'MIN-MAX' for a random pause between the two. A later call replaces it.
     *
     * Example: $step->thinkTime('1s-3s') or $step->thinkTime(Duration::seconds(1), Duration::seconds(3))
     *
     * @throws ConfigException naming think_time when the value is not a duration or a range, or
     *                         with $max when either argument is not one duration or $max is
     *                         shorter than $thinkTime
     */
    public function thinkTime(Duration|string $thinkTime, Duration|string|null $max = null): self
    {
        try {
            $this->thinkTime = DurationArgument::thinkTime('think_time', $thinkTime, $max);
        } catch (VoltTestException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigException when no verb was called
     */
    public function toArray(): array
    {
        $array = [
            'name' => $this->name,
            'request' => $this->request->toArray(),
        ];
        if ($this->extracts !== []) {
            $array['extract'] = array_map(static fn (Extractor $extract): array => $extract->toArray(), $this->extracts);
        }
        if ($this->checks !== []) {
            $array['checks'] = array_map(static fn (Check $check): array => $check->toArray(), $this->checks);
        }
        if ($this->thinkTime !== null) {
            $array['think_time'] = $this->thinkTime;
        }

        return $array;
    }

    /**
     * The step name and its URL when the URL is a path that needs VoltTest::target(), else null.
     *
     * @internal
     *
     * @return array{string, string}|null
     */
    public function relativeUrl(): ?array
    {
        $url = $this->request->relativeUrl();

        return $url === null ? null : [$this->name, $url];
    }

    /**
     * @throws InvalidRequestValidationException when the URL is not accepted, or the method can't have the body already set
     * @throws ConfigException when the verb got more than the URL
     */
    private function verb(string $method, string $url, int $argumentCount): self
    {
        // PHP drops extra positional arguments silently, so 1.x calls such as post($url, $body) would lose the body.
        if ($argumentCount > 1) {
            throw new ConfigException($this->prefix() . sprintf(
                '%s() takes only a URL in 2.0; pass the body with json(), form() or body()',
                strtolower($method)
            ));
        }
        $this->request->setMethod($method, $url);

        return $this;
    }

    /**
     * @param int $depth Arrays and objects around $value, counting $value itself.
     *
     * @throws ConfigException naming the value's path when it is NAN, INF or an object other than
     *                         \stdClass, or when the body nests more than MAX_JSON_DEPTH levels
     */
    private function checkJsonValue(mixed $value, string $path, int $depth = 1): void
    {
        if (is_float($value) && ! is_finite($value)) {
            throw new ConfigException($this->prefix() . sprintf('json() value at %s must be a finite number, got %s', $path, var_export($value, true)));
        }
        if (is_object($value) && ! $value instanceof \stdClass) {
            throw new ConfigException($this->prefix() . sprintf(
                'json() value at %s must be a string, number, true/false, null, array or \\stdClass, got %s',
                $path,
                get_debug_type($value)
            ));
        }
        if (is_array($value) || $value instanceof \stdClass) {
            if ($depth > self::MAX_JSON_DEPTH) {
                throw new ConfigException($this->prefix() . sprintf(
                    'json() body is nested more than %d levels deep or contains itself',
                    self::MAX_JSON_DEPTH
                ));
            }
            foreach ((array) $value as $key => $child) {
                $this->checkJsonValue($child, $path . '[' . var_export($key, true) . ']', $depth + 1);
            }
        }
    }

    /**
     * Adds $check after refusing a blank or invalid UTF-8 name, or a label another check in the
     * step already has. Strings are checked for UTF-8 first, because a /u regex fails on it.
     *
     * @throws ConfigException naming the step and $method
     */
    private function addCheck(string $method, Check $check): self
    {
        $name = $check->name();
        if ($name !== null) {
            if (preg_match('//u', $name) !== 1) {
                throw new ConfigException($this->prefix() . $method . '() name: must be valid UTF-8');
            }
            if (Blank::is($name)) {
                throw new ConfigException($this->prefix() . $method . '() name: is blank; leave it out to use the derived label');
            }
        }
        $label = $check->label();
        foreach ($this->checks as $k => $existing) {
            if ($existing->label() === $label) {
                throw new ConfigException($this->prefix() . sprintf(
                    '%s(): the label %s is already used by checks[%d]; set a name: that is unique in the step',
                    $method,
                    json_encode($label, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                    $k
                ));
            }
        }
        $this->checks[] = $check;

        return $this;
    }

    /**
     * @param int|array<array-key, mixed> $codes
     *
     * @return non-empty-list<int>
     *
     * @throws ConfigException naming the step and $method when the list is empty or a code is not
     *                         an int from 100 to 599
     */
    private function statusCodes(string $method, int|array $codes): array
    {
        $codes = is_int($codes) ? [$codes] : array_values($codes);
        if ($codes === []) {
            throw new ConfigException($this->prefix() . $method . '() needs at least one status code');
        }
        $valid = [];
        foreach ($codes as $code) {
            if (! is_int($code)) {
                throw new ConfigException($this->prefix() . sprintf(
                    '%s() takes status codes as ints, got %s',
                    $method,
                    get_debug_type($code) . (is_scalar($code) ? ' ' . var_export($code, true) : '')
                ));
            }
            if ($code < 100 || $code > 599) {
                throw new ConfigException($this->prefix() . sprintf('%s() takes HTTP status codes from 100 to 599, got %d', $method, $code));
            }
            $valid[] = $code;
        }

        return $valid;
    }

    private function prefix(): string
    {
        return sprintf("step '%s': ", $this->name);
    }
}
