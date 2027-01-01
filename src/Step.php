<?php

namespace VoltTest;

use VoltTest\Checks\Blank;
use VoltTest\Checks\Check;
use VoltTest\Checks\Comparison;
use VoltTest\Checks\FinalUrl;
use VoltTest\Checks\JsonPath;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\InvalidRequestValidationException;
use VoltTest\Exceptions\InvalidStepException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Extractors\Extract;

final class Step
{
    /**
     * How many levels deep a json() body can be. Without a limit, a body that contains itself
     * would run until PHP is out of memory. Must stay well under json_encode()'s limit of 512.
     */
    private const MAX_JSON_DEPTH = 64;

    // The JSON types a json is check takes.
    private const JSON_TYPES = ['array', 'object', 'string', 'number', 'bool', 'null'];

    private string $name;

    private Request $request;

    /** @var list<Extract> */
    private array $extracts = [];

    /** @var list<Check> */
    private array $checks = [];

    // Null means none; the scenario's think time applies.
    private ?string $thinkTime = null;

    /** @var list<string|array{expr: string, abort_on_fail: true, delay_abort?: string}> */
    private array $thresholds = [];

    private bool $oncePerVu = false;

    // follow_redirects and max_redirects; null means the test's http() setting applies.
    private ?bool $followRedirects = null;

    private ?int $maxRedirects = null;

    // discard_body; null means the test's http(discardBodies:) applies.
    private ?bool $discardBody = null;

    /** @var array<string, string> Preset cookies by name; empty means none. */
    private array $cookies = [];

    private bool $clearCookies = false;

    private bool $binaryResponse = false;

    // skip_if and only_if; at most one is set.
    private ?string $skipIf = null;

    private ?string $onlyIf = null;

    // repeat and foreach; at most one is set.
    /** @var array{until: string, max: int}|null */
    private ?array $repeat = null;

    /** @var array{var: string, in: string}|null */
    private ?array $forEach = null;

    public function __construct(string $name)
    {
        if (empty($name)) {
            throw new InvalidStepException('Step name cannot be empty');
        }
        $this->name = $name;
        $this->request = new Request($name);
    }

    public function __clone()
    {
        $this->request = clone $this->request;
    }

    /**
     * Sends a GET request. A later call of get(), post() or one of the others replaces the method and the
     * URL.
     *
     * Example: $step->get('/products?page=2')
     *
     * @param string $url An absolute http(s) URL, a URL starting with ${...}, or a path starting
     *                    with '/' that is appended to the base URL set with VoltTest::target().
     *                    After the `?`, write `${name|urlencode}` when a value can have a space or
     *                    a `&`.
     *
     * @throws InvalidRequestValidationException when the URL is not accepted, or a body method
     *                                           was already called (a GET request has no body)
     * @throws ConfigException when called with more than the URL
     */
    public function get(#[\SensitiveParameter] string $url): self
    {
        return $this->verb('GET', $url, func_num_args());
    }

    /**
     * Sends a POST request. Set the body with json(), form(), body(), multipart() or binaryBody().
     *
     * Example: $step->post('/login')->json(['email' => '${email}'])
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted
     * @throws ConfigException when called with more than the URL
     */
    public function post(#[\SensitiveParameter] string $url): self
    {
        return $this->verb('POST', $url, func_num_args());
    }

    /**
     * Sends a PUT request. Set the body with json(), form(), body(), multipart() or binaryBody().
     *
     * Example: $step->put('/items/1')->json(['name' => 'Lamp'])
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted
     * @throws ConfigException when called with more than the URL
     */
    public function put(#[\SensitiveParameter] string $url): self
    {
        return $this->verb('PUT', $url, func_num_args());
    }

    /**
     * Sends a PATCH request. Set the body with json(), form(), body(), multipart() or binaryBody().
     *
     * Example: $step->patch('/items/1')->json(['qty' => 2])
     *
     * @param string $url See get().
     *
     * @throws InvalidRequestValidationException when the URL is not accepted
     * @throws ConfigException when called with more than the URL
     */
    public function patch(#[\SensitiveParameter] string $url): self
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
    public function delete(#[\SensitiveParameter] string $url): self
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
     * @throws InvalidRequestValidationException when the URL is not accepted, or a body method
     *                                           was already called
     * @throws ConfigException when called with more than the URL
     */
    public function head(#[\SensitiveParameter] string $url): self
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
     * @throws InvalidRequestValidationException when the URL is not accepted, or a body method
     *                                           was already called
     * @throws ConfigException when called with more than the URL
     */
    public function options(#[\SensitiveParameter] string $url): self
    {
        return $this->verb('OPTIONS', $url, func_num_args());
    }

    /**
     * Sends a JSON body. An array is written into the test as JSON, so numbers, true/false, null
     * and nested arrays keep their type; a string is sent exactly as written. The Content-Type is
     * application/json unless header() sets one. A later body method replaces it.
     *
     * An empty PHP array is written as `[]`, so use `(object) []` for an empty JSON object inside the
     * body, and `json('{}')` for an empty object body. A string value that is exactly one reference, such
     * as '${qty}', is sent with the type of its value. A value from a data file, CSV or JSON, is always
     * text, so ['qty' => '${qty}'] sends "2": to send a number, write the body as a string, as in the
     * second example, or use '${expr: int(qty)}'. A key can't hold ${...}; in a body written as a string
     * it can.
     *
     * Example: $step->post('/cart')->json(['sku' => 'A-1', 'qty' => 2, 'price' => 19.9, 'gift' => false])
     * Example: $step->post('/cart')->json('{"sku":"A-1","qty":${qty}}')
     *
     * @param array<array-key, mixed>|string $body Values are strings, ints, floats, true/false,
     *                                             null, arrays or \stdClass objects.
     *
     * @throws ConfigException when a value is NAN, INF, another kind of object, or not valid UTF-8,
     *                         a key has a ${...}, or the body nests more than 64 levels or contains
     *                         itself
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
     * Sends a form body (application/x-www-form-urlencoded unless header() sets a Content-Type). Values
     * are written as given, ints as strings, and URL-encoded when the request is sent, after any ${...}
     * reference is replaced: a ${name} with no value is sent as %24%7Bname%7D. A field name can't hold
     * ${...}. A later body method replaces it.
     *
     * Example: $step->post('/cart')->form(['product_id' => '42', 'qty' => 2, 'email' => '${email}'])
     *
     * @param array<array-key, mixed> $fields Field names to string or int values.
     *
     * @throws ConfigException when a value is not a string or an int, or a name has a ${...}
     * @throws InvalidRequestValidationException on a GET, HEAD or OPTIONS step
     */
    public function form(array $fields): self
    {
        $written = [];
        foreach ($fields as $name => $value) {
            $this->checkFixed(
                'form',
                'field name',
                (string) $name,
                "write the form as text, such as body('cart%5B\${id}%5D%5Bqty%5D=3', contentType: 'application/x-www-form-urlencoded')"
            );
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
     * Content-Type unless header() sets one. A later body method replaces it.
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
     * Sends a multipart/form-data body, as a browser sends an upload form: each field is one part,
     * then each file, in field name order. Field values may hold ${...} references; names can't. A
     * file is a File, or a path string, which means File::path($string). The engine sets the
     * Content-Type with the part boundary, so toArray(), run() and cloud() throw when header() sets
     * one. run() and cloud() throw when a file given by path does not exist. A later body method
     * replaces it.
     *
     * Example: $step->post('/profile')->multipart(
     *     fields: ['name' => '${name}'],
     *     files: ['avatar' => File::path('fixtures/avatar.png', contentType: 'image/png'), 'cv' => 'fixtures/cv.pdf'],
     * )
     *
     * @param array<array-key, mixed> $fields Field names to string or int values.
     * @param array<array-key, mixed> $files Form field names to a File or a path string.
     *
     * @throws ConfigException when both are empty, a field value is not a string or an int, a file
     *                         is not a File or a non-blank path, a name has a line break, NUL or
     *                         ${...}, or a name is both a field and a file
     * @throws InvalidRequestValidationException on a GET, HEAD or OPTIONS step
     */
    public function multipart(array $fields = [], array $files = []): static
    {
        if ($fields === [] && $files === []) {
            throw new ConfigException($this->prefix() . 'multipart() needs at least one field or file');
        }
        $writtenFields = [];
        foreach ($fields as $name => $value) {
            $name = (string) $name;
            $this->checkPartName('field', $name);
            if (! is_string($value) && ! is_int($value)) {
                throw new ConfigException($this->prefix() . sprintf(
                    "multipart() field '%s' must be a string or an int, got %s",
                    $name,
                    get_debug_type($value)
                ));
            }
            $writtenFields[$name] = (string) $value;
        }
        $writtenFiles = [];
        foreach ($files as $name => $file) {
            $name = (string) $name;
            $this->checkPartName('file', $name);
            if (array_key_exists($name, $writtenFields)) {
                throw new ConfigException($this->prefix() . sprintf(
                    "multipart() name '%s' is both a field and a file; a name is one or the other",
                    $name
                ));
            }
            if (is_string($file)) {
                try {
                    $file = File::path($file);
                } catch (ConfigException $e) {
                    throw new ConfigException($this->prefix() . sprintf("multipart() file '%s': %s", $name, $e->getMessage()), 0, $e);
                }
            }
            if (! $file instanceof File) {
                throw new ConfigException($this->prefix() . sprintf(
                    "multipart() file '%s' must be a File or a path string, got %s",
                    $name,
                    get_debug_type($file)
                ));
            }
            $writtenFiles[$name] = $file;
        }
        $this->request->setMultipartBody($writtenFields, $writtenFiles);

        return $this;
    }

    /**
     * Sends these bytes as the body, exactly as given, with this Content-Type unless header() sets
     * one. Nothing in them is replaced. The engine accepts at most 10 MiB of such bytes in one
     * test, File::bytes() included. VoltTest Cloud does not take a binary body: cloud() dispatch
     * fails before anything is uploaded. A later body method replaces it.
     *
     * Example: $step->put('/images/42')->binaryBody(file_get_contents('photo.jpg'), contentType: 'image/jpeg')
     *
     * @throws ConfigException when $bytes is empty
     * @throws InvalidRequestValidationException on a GET, HEAD or OPTIONS step, or when the content
     *                                           type is blank or has a line break
     */
    public function binaryBody(#[\SensitiveParameter] string $bytes, string $contentType = 'application/octet-stream'): static
    {
        if ($bytes === '') {
            throw new ConfigException($this->prefix() . "binaryBody() needs at least one byte; to send an empty body, use body('', contentType: ...)");
        }
        $this->request->setBinaryBody($bytes, $contentType);

        return $this;
    }

    /**
     * Sets a request header, replacing one with the same name in any case. A list of values sends the
     * header once per value, in order. Host, User-Agent and Cookie take one value. A Content-Type set
     * here wins over the one json(), form(), body() or binaryBody() sends, in either call order; with
     * multipart(), toArray(), run() and cloud() throw, since the engine sets it with the part boundary.
     *
     * Example: $step->header('X-Request-Id', '${uuid}')
     * Example: $step->header('Accept', ['application/json', 'text/plain'])
     *
     * @param string|array<array-key, mixed> $value A string, or a non-empty list of strings.
     *
     * @throws InvalidRequestValidationException when the name is not a header name, the value is
     *                                           not a string or a non-empty list of strings, a
     *                                           value has a line break, or a Host header has more
     *                                           than one value
     */
    public function header(string $name, #[\SensitiveParameter] string|array $value): self
    {
        $this->request->addHeader($name, $value);

        return $this;
    }

    /**
     * Sets the Host header: the host the request is sent as, e.g. to reach one virtual host
     * through an IP address. The request still goes to the URL's host. It replaces a Host set
     * with header().
     *
     * Example: $step->get('http://10.0.0.5/health')->host('shop.example.com')
     *
     * @throws ConfigException naming the step when the host is blank
     * @throws InvalidRequestValidationException when the host has a line break
     */
    public function host(string $host): static
    {
        $this->checkUtf8('host', 'host', $host);
        if (Blank::is($host)) {
            throw new ConfigException($this->prefix() . "host() is blank; pass a host name such as 'shop.example.com'");
        }
        $this->request->addHeader('Host', $host);

        return $this;
    }

    /**
     * Sets the Authorization header to 'Bearer <token>'. ${env.NAME} reads the environment variable
     * VOLT_TEST_ENV_NAME while the test runs. run(env: ['NAME' => ...]) and cloud(env: ...) can give its
     * value instead.
     *
     * Example: $step->bearer('${env.API_TOKEN}')
     * Example: $step->bearer('${token}')
     *
     * @throws InvalidRequestValidationException when the token has a line break
     */
    public function bearer(#[\SensitiveParameter] string $token): self
    {
        $this->request->addHeader('Authorization', 'Bearer ' . $token);

        return $this;
    }

    /**
     * Sets the Authorization header to HTTP Basic auth for this user and password. The values must be
     * written out. To read them while the test runs, use
     * `header('Authorization', 'Basic ${env.LOGIN|base64}')` instead, where `LOGIN` is `user:password`.
     *
     * Example: $step->basicAuth('admin', 'secret')
     *
     * @throws ConfigException when either value contains ${, or the user contains ':'
     */
    public function basicAuth(#[\SensitiveParameter] string $user, #[\SensitiveParameter] string $password): self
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

    /**
     * Reads a value from the JSON response body into $variable, which later steps of the
     * iteration use as ${variable} in a URL, header or body. "$." in front of the path is optional;
     * a path starting with [0] or [*] reads a response that is a list. When the path finds several
     * values, pick: says which to take; without it, a [*] path takes the first.
     *
     * A miss (nothing found, or a JSON null) sets the variable to "". With required: true a miss is also
     * a failed check named "extract <variable>", which by default is OnFail::Abort: it makes the result
     * Failed and ends the virtual user's current iteration. onFail: changes that and only applies with
     * required: true.
     *
     * Example: $step->extractJson('token', 'data.access_token', required: true)
     * Example: $step->extractJson('product_id', 'items[*].id', pick: Pick::Random, required: true)
     * Example: $step->extractJson('first_id', '[0].id', required: true, onFail: OnFail::Record)
     *
     * @param string $path A key, key[N] or key[*], or a dotted path of them, optionally starting
     *                     with [N] or [*]. No filters, bracket keys or negative indexes.
     *
     * @throws ConfigException naming the step when $variable is blank or not valid UTF-8, $path is not a
     *                         supported path or has a ${...}, onFail: is given without required: true, or
     *                         the name "extract <variable>" of a required extractor is already used by a
     *                         check or another required extractor in the step
     */
    public function extractJson(string $variable, string $path, ?Pick $pick = null, bool $required = false, ?OnFail $onFail = null): self
    {
        $this->extractVariable('extractJson', $variable);
        $selector = $this->jsonPath('extractJson', $path, true);

        return $this->addExtract('extractJson', new Extract($variable, $selector, null, 'json', $required, $onFail, $pick));
    }

    /**
     * Reads the response header $header into $variable, which later steps of the iteration use as
     * ${variable}. The name is matched in any case. When redirects are followed it reads the final
     * response, so a redirect's Location is not seen. A miss (no such header, or an empty one) sets the
     * variable to "". With required: true a miss is also a failed check named "extract <variable>",
     * OnFail::Abort unless onFail: says otherwise.
     *
     * Example: $step->extractHeader('request_id', 'X-Request-Id', required: true)
     *
     * @throws ConfigException naming the step when $variable is blank or not valid UTF-8, $header is
     *                         blank, not valid UTF-8 or not a header name, onFail: is given without
     *                         required: true, or the name "extract <variable>" is already used by a check
     *                         or another required extractor in the step
     */
    public function extractHeader(string $variable, string $header, bool $required = false, ?OnFail $onFail = null): self
    {
        $this->extractVariable('extractHeader', $variable);
        $header = $this->headerName('extractHeader', $header);

        return $this->addExtract('extractHeader', new Extract($variable, $header, null, 'header', $required, $onFail));
    }

    /**
     * Reads the cookie $cookie into $variable, which later steps of the iteration use as ${variable}. It
     * is read from the Set-Cookie headers of the response and of any redirect followed to reach it. A
     * miss sets the variable to ""; with required: true it is also a failed check named
     * "extract <variable>", OnFail::Abort unless onFail: says otherwise.
     *
     * Example: $step->extractCookie('session', 'PHPSESSID', required: true)
     *
     * @throws ConfigException naming the step when $variable is blank or not valid UTF-8, $cookie is
     *                         blank, not valid UTF-8 or not a cookie name, onFail: is given without
     *                         required: true, or the name "extract <variable>" is already used by a check
     *                         or another required extractor in the step
     */
    public function extractCookie(string $variable, string $cookie, bool $required = false, ?OnFail $onFail = null): self
    {
        $this->extractVariable('extractCookie', $variable);
        $cookie = $this->token('extractCookie', 'cookie', $cookie, 'session');

        return $this->addExtract('extractCookie', new Extract($variable, $cookie, null, 'cookie', $required, $onFail));
    }

    /**
     * Reads the first capture group of $pattern's match in the response body into $variable,
     * which later steps of the iteration use as ${variable}. $pattern is RE2 syntax written without
     * delimiters, such as 'name="_token" value="([^"]+)"'; a pattern with no capture group never
     * finds a value. The engine checks the syntax before the first request. pick: chooses among
     * several matches; without it the first match is taken.
     *
     * A miss sets the variable to ""; with required: true it is also a failed check named
     * "extract <variable>", OnFail::Abort unless onFail: says otherwise.
     *
     * Example: $step->extractRegex('csrf', 'name="_token" value="([^"]+)"', required: true)
     * Example: $step->extractRegex('order_ids', 'data-order="([0-9]+)"', pick: Pick::All)
     *
     * @throws ConfigException naming the step when $variable is blank or not valid UTF-8, $pattern is
     *                         blank or not valid UTF-8, onFail: is given without required: true, or the
     *                         name "extract <variable>" is already used by a check or another required
     *                         extractor in the step
     */
    public function extractRegex(string $variable, string $pattern, ?Pick $pick = null, bool $required = false, ?OnFail $onFail = null): self
    {
        $this->extractVariable('extractRegex', $variable);
        $this->checkUtf8('extractRegex', 'pattern', $pattern);
        if (Blank::is($pattern)) {
            throw new ConfigException($this->prefix() . 'extractRegex() pattern is blank; pass an RE2 pattern whose first capture group holds the value');
        }

        return $this->addExtract('extractRegex', new Extract($variable, $pattern, null, 'regex', $required, $onFail, $pick));
    }

    /**
     * Reads the trimmed text, or the attribute $attribute, of an element $selector matches in
     * the HTML response body into $variable, which later steps of the iteration use as ${variable}.
     * Without pick: it reads the first element, and an empty value is a miss; pick: chooses among the
     * elements whose value is not empty. The HTML parser lowercases attribute names, so write
     * $attribute in lowercase. The engine checks the CSS before the first request.
     *
     * A miss sets the variable to ""; with required: true it is also a failed check named
     * "extract <variable>", OnFail::Abort unless onFail: says otherwise.
     *
     * Example: $step->extractHtml('title', 'h1')
     * Example: $step->extractHtml('csrf', 'input[name=_token]', 'value', required: true)
     * Example: $step->extractHtml('product_url', 'a.product', attribute: 'href', pick: Pick::Random)
     *
     * @param string|null $attribute Leave it out to read the text.
     *
     * @throws ConfigException naming the step when $variable or $selector is blank or not valid UTF-8,
     *                         $attribute is given blank or not valid UTF-8, $selector or $attribute has a
     *                         ${...}, onFail: is given without required: true, or the name
     *                         "extract <variable>" is already used by a check or another required
     *                         extractor in the step
     */
    public function extractHtml(string $variable, string $selector, ?string $attribute = null, ?Pick $pick = null, bool $required = false, ?OnFail $onFail = null): self
    {
        $this->extractVariable('extractHtml', $variable);
        $selector = $this->cssSelector('extractHtml', $selector);
        if ($attribute !== null) {
            $this->checkUtf8('extractHtml', 'attribute', $attribute);
            if (Blank::is($attribute)) {
                throw new ConfigException($this->prefix() . 'extractHtml() attribute is blank; leave attribute out to read the text');
            }
            $this->checkFixed('extractHtml', 'attribute', $attribute, 'use a fixed attribute name');
        }

        return $this->addExtract('extractHtml', new Extract($variable, $selector, $attribute, 'html', $required, $onFail, $pick));
    }

    /**
     * Checks that the response status is one of $codes. A failed status check makes the result
     * Failed unless onFail: says otherwise. With OnFail::Record it is only counted, and it does not
     * change which responses count as failed requests.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The name must be unique in the step.
     *
     * Example: $step->checkStatus(200)
     * Example: $step->checkStatus([200, 201], name: 'created', onFail: OnFail::Abort)
     *
     * @param int|array<array-key, mixed> $codes One HTTP status code from 100 to 599, or a non-empty list of them.
     *
     * @throws ConfigException naming the step when a code is not an int from 100 to 599, the list is
     *                         empty, name: is blank or not valid UTF-8, or the name is already used by
     *                         another check in the step
     */
    public function checkStatus(int|array $codes, ?string $name = null, OnFail $onFail = OnFail::Fail): self
    {
        return $this->addCheck('checkStatus', new Check('status', null, 'in', $this->statusCodes('checkStatus', $codes), $name, $onFail));
    }

    /**
     * Checks that the response status is none of $codes. Every other status then counts as good, also
     * a 404 or 429; to accept only the right ones, use checkStatus(). A failed status check makes the
     * result Failed unless onFail: says otherwise. With OnFail::Record it is only counted, and it does
     * not change which responses count as failed requests.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The name must be unique in the step.
     *
     * Example: $step->checkStatusNot([500, 502, 503])
     *
     * @param int|array<array-key, mixed> $codes One HTTP status code from 100 to 599, or a non-empty list of them.
     *
     * @throws ConfigException naming the step when a code is not an int from 100 to 599, the list is
     *                         empty, name: is blank or not valid UTF-8, or the name is already used by
     *                         another check in the step
     */
    public function checkStatusNot(int|array $codes, ?string $name = null, OnFail $onFail = OnFail::Fail): self
    {
        return $this->addCheck('checkStatusNot', new Check('status', null, 'not_in', $this->statusCodes('checkStatusNot', $codes), $name, $onFail));
    }

    /**
     * Checks that the response status is from $low to $high, both included. A failed status check
     * makes the result Failed unless onFail: says otherwise. With OnFail::Record it is only counted,
     * and it does not change which responses count as failed requests.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The name must be unique in the step.
     *
     * Example: $step->checkStatusBetween(200, 299)
     *
     * @param int $low An HTTP status code from 100 to 599.
     * @param int $high An HTTP status code from $low to 599.
     *
     * @throws ConfigException naming the step when a code is not from 100 to 599, $low is above $high,
     *                         name: is blank or not valid UTF-8, or the name is already used by another
     *                         check in the step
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
     * Checks that the response header $header equals $value. The name is matched in any case; when the
     * header repeats, any of its values may match. The value is compared exactly, and a ${var} in it is
     * compared as written. A failed check is only counted: it doesn't make the result Failed. For that,
     * add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name never shows the value, so two checks of one
     * header need names.
     *
     * Example: $step->checkHeader(header: 'Cache-Control', value: 'no-store')
     *
     * @throws ConfigException naming the step when $header is blank or not a header name, a string is not
     *                         valid UTF-8, name: is blank, or the name is already used by another check
     *                         in the step
     */
    public function checkHeader(string $header, #[\SensitiveParameter] string $value, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $header = $this->headerName('checkHeader', $header);
        $this->checkUtf8('checkHeader', 'value', $value);

        return $this->addCheck('checkHeader', new Check('header', $header, 'equals', $value, $name, $onFail));
    }

    /**
     * Checks that the response header $header, matched in any case, contains $text. A ${var} in $text is
     * compared as written. A failed check is only counted: it doesn't make the result Failed. For that,
     * add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkHeaderContains(header: 'Content-Type', text: 'json')
     *
     * @throws ConfigException naming the step when $header is blank or not a header name, $text is empty,
     *                         a string is not valid UTF-8, name: is blank, or the name is already used by
     *                         another check in the step
     */
    public function checkHeaderContains(string $header, #[\SensitiveParameter] string $text, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $header = $this->headerName('checkHeaderContains', $header);
        $this->checkNotEmpty('checkHeaderContains', 'text', $text);

        return $this->addCheck('checkHeaderContains', new Check('header', $header, 'contains', $text, $name, $onFail));
    }

    /**
     * Checks that the response has the header $header, matched in any case. A failed check is only
     * counted: it doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkHeaderExists(header: 'X-Request-Id')
     *
     * @throws ConfigException naming the step when $header is blank, not a header name or not valid
     *                         UTF-8, name: is blank, or the name is already used by another check in the
     *                         step
     */
    public function checkHeaderExists(string $header, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $header = $this->headerName('checkHeaderExists', $header);

        return $this->addCheck('checkHeaderExists', new Check('header', $header, 'exists', true, $name, $onFail));
    }

    /**
     * Checks that the response header $header, matched in any case, matches $pattern, in RE2 syntax with
     * no delimiters: '^ok$', not '/^ok$/'. A ${var} in it is read as written. The engine checks the
     * syntax before the first request. A failed check is only counted: it doesn't make the result Failed.
     * For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkHeaderMatches(header: 'ETag', pattern: '^"[a-f0-9]+"$')
     *
     * @throws ConfigException naming the step when $header is blank or not a header name, $pattern is
     *                         empty, a string is not valid UTF-8, name: is blank, or the name is already
     *                         used by another check in the step
     */
    public function checkHeaderMatches(string $header, #[\SensitiveParameter] string $pattern, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $header = $this->headerName('checkHeaderMatches', $header);
        $this->checkNotEmpty('checkHeaderMatches', 'pattern', $pattern);

        return $this->addCheck('checkHeaderMatches', new Check('header', $header, 'matches', $pattern, $name, $onFail));
    }

    /**
     * Checks that the response body equals $body exactly; '' checks for an empty body. A ${var} in $body
     * is compared as written. A failed check is only counted: it doesn't make the result Failed. For
     * that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name shows the value, so set one when the value
     * is secret.
     *
     * Example: $step->checkBodyEquals(body: 'OK')
     *
     * @throws ConfigException naming the step when $body or name: is not valid UTF-8, name: is blank, or
     *                         the name is already used by another check in the step
     */
    public function checkBodyEquals(#[\SensitiveParameter] string $body, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $this->checkUtf8('checkBodyEquals', 'body', $body);

        return $this->addCheck('checkBodyEquals', new Check('body', null, 'equals', $body, $name, $onFail));
    }

    /**
     * Checks that the response body contains $text. A ${var} in $text is compared as written. A failed
     * check is only counted: it doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name shows the value, so set one when the value
     * is secret.
     *
     * Example: $step->checkBodyContains(text: 'Order placed')
     *
     * @throws ConfigException naming the step when $text is empty, a string is not valid UTF-8, name: is
     *                         blank, or the name is already used by another check in the step
     */
    public function checkBodyContains(#[\SensitiveParameter] string $text, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $this->checkNotEmpty('checkBodyContains', 'text', $text);

        return $this->addCheck('checkBodyContains', new Check('body', null, 'contains', $text, $name, $onFail));
    }

    /**
     * Checks that the response body does not contain $text. A ${var} in $text is compared as written. A
     * failed check is only counted: it doesn't make the result Failed. For that, add
     * `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name shows the value, so set one when the value
     * is secret.
     *
     * Example: $step->checkBodyNotContains(text: 'Fatal error')
     *
     * @throws ConfigException naming the step when $text is empty, a string is not valid UTF-8, name: is
     *                         blank, or the name is already used by another check in the step
     */
    public function checkBodyNotContains(#[\SensitiveParameter] string $text, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $this->checkNotEmpty('checkBodyNotContains', 'text', $text);

        return $this->addCheck('checkBodyNotContains', new Check('body', null, 'not_contains', $text, $name, $onFail));
    }

    /**
     * Checks that the response body matches $pattern, in RE2 syntax with no delimiters: '^ok$', not
     * '/^ok$/'. A ${var} in it is read as written. The engine checks the syntax before the first request.
     * A failed check is only counted: it doesn't make the result Failed. For that, add
     * `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkBodyMatches(pattern: '"id":\s*[0-9]+')
     *
     * @throws ConfigException naming the step when $pattern is empty, a string is not valid UTF-8, name:
     *                         is blank, or the name is already used by another check in the step
     */
    public function checkBodyMatches(#[\SensitiveParameter] string $pattern, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $this->checkNotEmpty('checkBodyMatches', 'pattern', $pattern);

        return $this->addCheck('checkBodyMatches', new Check('body', null, 'matches', $pattern, $name, $onFail));
    }

    /**
     * Checks the size of the decoded response body, in bytes. Give exactly one of below:, atMost:,
     * above:, atLeast: or exactly:, as a named argument: an int number of bytes, or a string with an
     * optional unit (b, kb, mb, gb, kib, mib or gib; kb is 1000 bytes, kib 1024), any case. A failed
     * check is only counted: it doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkBodySize(below: '50kb')
     * Example: $step->checkBodySize(above: 0, name: 'has a body')
     *
     * @param int|string|null $below Passes when the size is less than this.
     * @param int|string|null $atMost Passes when the size is this or less.
     * @param int|string|null $above Passes when the size is more than this.
     * @param int|string|null $atLeast Passes when the size is this or more.
     * @param int|string|null $exactly Passes when the size is this.
     *
     * @throws ConfigException naming the step when not exactly one of the five is given, the value is not
     *                         a whole number of bytes, has an operator in it or is below: 0, name: is
     *                         blank or not valid UTF-8, or the name is already used by another check in
     *                         the step
     */
    public function checkBodySize(
        int|string|null $below = null,
        int|string|null $atMost = null,
        int|string|null $above = null,
        int|string|null $atLeast = null,
        int|string|null $exactly = null,
        ?string $name = null,
        OnFail $onFail = OnFail::Record,
    ): self {
        try {
            $size = Comparison::size('checkBodySize', compact('below', 'atMost', 'above', 'atLeast', 'exactly'));
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this->addCheck('checkBodySize', new Check('body', null, 'size', $size, $name, $onFail));
    }

    /**
     * Checks that the response body is empty. A failed check is only counted: it doesn't make the result
     * Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkBodyEmpty()
     *
     * @throws ConfigException naming the step when name: is blank or not valid UTF-8, or the name is
     *                         already used by another check in the step
     */
    public function checkBodyEmpty(?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        return $this->addCheck('checkBodyEmpty', new Check('body', null, 'empty', true, $name, $onFail));
    }

    /**
     * Checks that the value at $path in the JSON response body equals $value. A string equals a JSON
     * string with the same text, true/false a JSON boolean, and a number a JSON number with the same
     * exact decimal value (42 equals 42.0); there is no conversion between them. A ${var} in a string is
     * compared as written. A failed check is only counted: it doesn't make the result Failed. For that,
     * add `onFail: OnFail::Fail`.
     *
     * Paths look like "data.items[0].id"; "$." in front is optional. Without `name:`, the SDK names the
     * check itself, and a later version can choose another name. Set `name:` to find the check in the
     * result. The SDK's name shows the value, so set one when the value is secret.
     *
     * Example: $step->checkJson(path: 'data.status', value: 'paid')
     * Example: $step->checkJson(path: 'order.id', value: new JsonNumber('12345678901234567890'))
     *
     * @param string $path A key, a key[N], or a dotted path of them. No wildcards, filters or
     *                     bracket keys, and it can't start with a list index.
     * @param string|int|float|bool|JsonNumber|null $value A string, int, finite float, true/false,
     *                                                     or a JsonNumber for a number a float
     *                                                     can't hold exactly. To check for null,
     *                                                     use checkJsonType(type: 'null').
     *
     * @throws ConfigException naming the step when $path is not a supported path or has a ${...}, $value
     *                         is null, not finite or a whole float of 2^53 or more, a string is not valid
     *                         UTF-8, name: is blank, or the name is already used by another check in the
     *                         step
     */
    public function checkJson(
        string $path,
        #[\SensitiveParameter]
        string|int|float|bool|JsonNumber|null $value,
        ?string $name = null,
        OnFail $onFail = OnFail::Record,
    ): self {
        $selector = $this->jsonPath('checkJson', $path);
        $value = $this->jsonScalar('checkJson', $path, $value);

        return $this->addCheck('checkJson', new Check('json', $selector, 'equals', $value, $name, $onFail));
    }

    /**
     * Checks that the JSON response body has a value at $path; an explicit null counts. A failed check is
     * only counted: it doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkJsonExists(path: 'data.token')
     *
     * @throws ConfigException naming the step when $path is not a supported path or has a ${...}, a
     *                         string is not valid UTF-8, name: is blank, or the name is already used by
     *                         another check in the step
     */
    public function checkJsonExists(string $path, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $selector = $this->jsonPath('checkJsonExists', $path);

        return $this->addCheck('checkJsonExists', new Check('json', $selector, 'exists', true, $name, $onFail));
    }

    /**
     * Checks that the JSON response body has no value at $path: a key is missing, a parent is not an
     * object or list, or an index is out of range. A body that is not JSON fails. A failed check is only
     * counted: it doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkJsonMissing(path: 'error')
     *
     * @throws ConfigException naming the step when $path is not a supported path or has a ${...}, a
     *                         string is not valid UTF-8, name: is blank, or the name is already used by
     *                         another check in the step
     */
    public function checkJsonMissing(string $path, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $selector = $this->jsonPath('checkJsonMissing', $path);

        return $this->addCheck('checkJsonMissing', new Check('json', $selector, 'missing', true, $name, $onFail));
    }

    /**
     * Checks that the value at $path in the JSON response body is of the JSON type $type. A failed check
     * is only counted: it doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkJsonType(path: 'data.items', type: 'array')
     *
     * @param string $type One of 'array', 'object', 'string', 'number', 'bool' or 'null'.
     *
     * @throws ConfigException naming the step when $path is not a supported path or has a ${...}, $type
     *                         is not one of the six, a string is not valid UTF-8, name: is blank, or the
     *                         name is already used by another check in the step
     */
    public function checkJsonType(string $path, string $type, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $selector = $this->jsonPath('checkJsonType', $path);
        if (! in_array($type, self::JSON_TYPES, true)) {
            $this->checkUtf8('checkJsonType', 'type', $type);

            throw new ConfigException($this->prefix() . sprintf(
                'checkJsonType() type must be one of "array", "object", "string", "number", "bool" or "null", got %s',
                Check::quoteShort($type)
            ));
        }

        return $this->addCheck('checkJsonType', new Check('json', $selector, 'is', $type, $name, $onFail));
    }

    /**
     * Checks the length of the list at $path in the JSON response body. Give exactly one of exactly:,
     * below:, atMost:, above: or atLeast:, as a named argument. With a plain number, the list must have
     * exactly that length: `checkJsonCount('data.items', 20)` passes for a list of 20. A value that is
     * not a list fails. A failed check is only counted: it doesn't make the result Failed. For that, add
     * `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkJsonCount(path: 'data.items', above: 0)
     * Example: $step->checkJsonCount(path: 'data.items', exactly: 20, name: 'full page')
     *
     * @param int|null $exactly Passes when the length is this.
     * @param int|null $below Passes when the length is less than this.
     * @param int|null $atMost Passes when the length is this or less.
     * @param int|null $above Passes when the length is more than this.
     * @param int|null $atLeast Passes when the length is this or more.
     *
     * @throws ConfigException naming the step when $path is not a supported path or has a ${...}, not
     *                         exactly one of the five is given, the value is negative or below: 0, name:
     *                         is blank or not valid UTF-8, or the name is already used by another check
     *                         in the step
     */
    public function checkJsonCount(
        string $path,
        ?int $exactly = null,
        ?int $below = null,
        ?int $atMost = null,
        ?int $above = null,
        ?int $atLeast = null,
        ?string $name = null,
        OnFail $onFail = OnFail::Record,
    ): self {
        $selector = $this->jsonPath('checkJsonCount', $path);

        try {
            $count = Comparison::count('checkJsonCount', compact('below', 'atMost', 'above', 'atLeast', 'exactly'));
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this->addCheck('checkJsonCount', new Check('json', $selector, 'count', $count, $name, $onFail));
    }

    /**
     * Checks that the value at $path in the JSON response body is a string that matches $pattern, in RE2
     * syntax with no delimiters: '^ok$', not '/^ok$/'. Any other type fails. A ${var} in it is read as
     * written. The engine checks the syntax before the first request. A failed check is only counted: it
     * doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkJsonMatches(path: 'data.email', pattern: '@example\.com$')
     *
     * @throws ConfigException naming the step when $path is not a supported path or has a ${...},
     *                         $pattern is empty, a string is not valid UTF-8, name: is blank, or the name
     *                         is already used by another check in the step
     */
    public function checkJsonMatches(string $path, #[\SensitiveParameter] string $pattern, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $selector = $this->jsonPath('checkJsonMatches', $path);
        $this->checkNotEmpty('checkJsonMatches', 'pattern', $pattern);

        return $this->addCheck('checkJsonMatches', new Check('json', $selector, 'matches', $pattern, $name, $onFail));
    }

    /**
     * Checks that the value at $path in the JSON response body is a list with an element equal to $value,
     * compared as checkJson() compares. It does not look inside strings: to check part of a string, use
     * checkJsonMatches(). A ${var} in a string is compared as written. A failed check is only counted: it
     * doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name shows the value, so set one when the value
     * is secret.
     *
     * Example: $step->checkJsonContains(path: 'data.tags', value: 'sale')
     *
     * @param string|int|float|bool|JsonNumber|null $value A string ('' included), int, finite
     *                                                     float, true/false, or a JsonNumber.
     *
     * @throws ConfigException naming the step when $path is not a supported path or has a ${...}, $value
     *                         is null, not finite or a whole float of 2^53 or more, a string is not valid
     *                         UTF-8, name: is blank, or the name is already used by another check in the
     *                         step
     */
    public function checkJsonContains(
        string $path,
        #[\SensitiveParameter]
        string|int|float|bool|JsonNumber|null $value,
        ?string $name = null,
        OnFail $onFail = OnFail::Record,
    ): self {
        $selector = $this->jsonPath('checkJsonContains', $path);
        $value = $this->jsonScalar('checkJsonContains', $path, $value);

        return $this->addCheck('checkJsonContains', new Check('json', $selector, 'contains', $value, $name, $onFail));
    }

    /**
     * Checks that the HTML response body has an element that matches the CSS selector $selector. The
     * engine checks the selector before the first request. A failed check is only counted: it doesn't
     * make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkHtmlExists(selector: 'form#checkout')
     *
     * @throws ConfigException naming the step when $selector is blank, has a ${...} or is not valid
     *                         UTF-8, name: is blank, or the name is already used by another check in the
     *                         step
     */
    public function checkHtmlExists(string $selector, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $selector = $this->cssSelector('checkHtmlExists', $selector);

        return $this->addCheck('checkHtmlExists', new Check('html', $selector, 'exists', true, $name, $onFail));
    }

    /**
     * Checks that the text of the first element matching the CSS selector $selector equals $text. The
     * engine compares the element's text with the white space at both ends trimmed, so pass $text without
     * it. A ${var} in $text is compared as written. A failed check is only counted: it doesn't make the
     * result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name shows the value, so set one when the value
     * is secret.
     *
     * Example: $step->checkHtmlText(selector: 'h1', text: 'Order placed')
     *
     * @throws ConfigException naming the step when $selector is blank or has a ${...}, a string is not
     *                         valid UTF-8, name: is blank, or the name is already used by another check
     *                         in the step
     */
    public function checkHtmlText(string $selector, #[\SensitiveParameter] string $text, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $selector = $this->cssSelector('checkHtmlText', $selector);
        $this->checkUtf8('checkHtmlText', 'text', $text);

        return $this->addCheck('checkHtmlText', new Check('html', $selector, 'equals', $text, $name, $onFail));
    }

    /**
     * Checks the time of this step's request, from just before the request is sent until the whole answer
     * has arrived, redirects included. Limits (thresholds) such as p95 use the same time. Give exactly
     * one of below:, atMost:, above:, atLeast: or exactly:, as a named argument: a Duration, or a string
     * with a number and one unit (us, ms, s or m) such as '500ms' or '1.5s'. A failed check is only
     * counted: it doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkResponseTime(below: '500ms')
     * Example: $step->checkResponseTime(atMost: Duration::seconds(2), onFail: OnFail::Fail)
     *
     * @param Duration|string|null $below Passes when the time is less than this.
     * @param Duration|string|null $atMost Passes when the time is this or less.
     * @param Duration|string|null $above Passes when the time is more than this.
     * @param Duration|string|null $atLeast Passes when the time is this or more.
     * @param Duration|string|null $exactly Passes when the time is this.
     *
     * @throws ConfigException naming the step when not exactly one of the five is given, the value is not
     *                         a duration, has an operator in it or is below: 0, name: is blank or not
     *                         valid UTF-8, or the name is already used by another check in the step
     */
    public function checkResponseTime(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
        ?string $name = null,
        OnFail $onFail = OnFail::Record,
    ): self {
        try {
            $duration = Comparison::duration('checkResponseTime', compact('below', 'atMost', 'above', 'atLeast', 'exactly'));
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this->addCheck('checkResponseTime', new Check('timing', null, 'duration', $duration, $name, $onFail));
    }

    /**
     * Checks that the final URL, after any redirects, equals $url exactly. With redirects off, the final
     * URL is the request URL. A ${var} in $url is compared as written. A failed check is only counted: it
     * doesn't make the result Failed. For that, add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name shows the value, so set one when the value
     * is secret.
     *
     * Example: $step->checkFinalUrl(url: 'https://shop.example.com/cart')
     *
     * @param string $url An absolute http(s) URL with a lower-case scheme, a host, a numeric port if any,
     *                    and valid %XX escapes. To check part of it, use checkFinalUrlContains(), which
     *                    also looks in the part after the `?`.
     *
     * @throws ConfigException naming the step when $url is not an absolute http(s) URL, a string is not
     *                         valid UTF-8, name: is blank, or the name is already used by another check
     *                         in the step
     */
    public function checkFinalUrl(#[\SensitiveParameter] string $url, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $this->checkUtf8('checkFinalUrl', 'url', $url);
        // The engine compares with Go's url.URL.String(), so a value Go can't parse, or one
        // without a lower-case scheme and a host, would fail on every request.
        if (! FinalUrl::isValid($url)) {
            throw new ConfigException($this->prefix() . 'checkFinalUrl() takes an absolute http(s) URL, got ' . FinalUrl::refused($url));
        }

        return $this->addCheck('checkFinalUrl', new Check('url', null, 'equals', $url, $name, $onFail));
    }

    /**
     * Checks that the final URL, after any redirects, contains $text. The part after the `?` counts too:
     * '/cart' is also in `/login?next=/cart`. To be sure that no redirect led to another page, use
     * checkFinalUrl(). With redirects off, the final URL is the request URL. A ${var} in $text is
     * compared as written. A failed check is only counted: it doesn't make the result Failed. For that,
     * add `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name shows the value, so set one when the value
     * is secret.
     *
     * Example: $step->post('/checkout')->checkFinalUrlContains(text: '/thank-you')
     *
     * @throws ConfigException naming the step when $text is empty, a string is not valid UTF-8, name: is
     *                         blank, or the name is already used by another check in the step
     */
    public function checkFinalUrlContains(#[\SensitiveParameter] string $text, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $this->checkNotEmpty('checkFinalUrlContains', 'text', $text);

        return $this->addCheck('checkFinalUrlContains', new Check('url', null, 'contains', $text, $name, $onFail));
    }

    /**
     * Checks that the final URL, after any redirects, matches $pattern, in RE2 syntax with no delimiters:
     * '^ok$', not '/^ok$/'. Start the pattern with `^` and the whole address, or it can also match in the
     * part after the `?`, such as in `/login?next=/orders/15`. With redirects off, the final URL is the
     * request URL. A ${var} in it is read as written. The engine checks the syntax before the first
     * request. A failed check is only counted: it doesn't make the result Failed. For that, add
     * `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result. The SDK's name shows the pattern, so set one when the
     * pattern is secret.
     *
     * Example: $step->checkFinalUrlMatches(pattern: '^https://shop\.example\.com/orders/[0-9]+$')
     *
     * @throws ConfigException naming the step when $pattern is empty, a string is not valid UTF-8, name:
     *                         is blank, or the name is already used by another check in the step
     */
    public function checkFinalUrlMatches(#[\SensitiveParameter] string $pattern, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $this->checkNotEmpty('checkFinalUrlMatches', 'pattern', $pattern);

        return $this->addCheck('checkFinalUrlMatches', new Check('url', null, 'matches', $pattern, $name, $onFail));
    }

    /**
     * Checks that the response, or a redirect followed to reach it, sets the cookie $cookie in a
     * Set-Cookie header. A failed check is only counted: it doesn't make the result Failed. For that, add
     * `onFail: OnFail::Fail`.
     *
     * Without `name:`, the SDK names the check itself, and a later version can choose another name. Set
     * `name:` to find the check in the result.
     *
     * Example: $step->checkCookieExists(cookie: 'session')
     *
     * @throws ConfigException naming the step when $cookie is blank, not a cookie name or not valid
     *                         UTF-8, name: is blank, or the name is already used by another check in the
     *                         step
     */
    public function checkCookieExists(string $cookie, ?string $name = null, OnFail $onFail = OnFail::Record): self
    {
        $cookie = $this->token('checkCookieExists', 'cookie', $cookie, 'session');

        return $this->addCheck('checkCookieExists', new Check('cookie', $cookie, 'exists', true, $name, $onFail));
    }

    /**
     * Checks that the expression $expr is true for the response. It is written as in skipIf() and reads
     * the same names, with this response's status and the values this step extracted, and also body,
     * duration_ms, json('path'), header('name') and cookie('name'). Headers and cookies are text: a
     * number needs int(), as in `int(header('X-Count')) > 0`. A data column, extracted value or forEach()
     * variable named body or duration_ms hides the response's; a vars() entry does not. A JSON path that
     * isn't in the response and a variable with no value both read as "", so `json("user.id") == user_id`
     * is true when both are missing, as after a failed login. Check that the variable is not "" first, as
     * the last example does.
     *
     * A failed assert is only counted: it doesn't make the result Failed. For that, add
     * `onFail: OnFail::Fail`. An $expr that can't be evaluated, or is not true or false, fails the assert
     * in the same way; in skipIf() it fails the request. The name is required, and unique in the step.
     *
     * Example: $step->assert("status == 200 && len(json('items')) > 0", name: 'has items')
     * Example: $step->assert('duration_ms < 500', name: 'fast', onFail: OnFail::Fail)
     * Example: $step->assert('user_id != "" && json("user.id") == user_id', name: 'own profile', onFail: OnFail::Fail)
     *
     * @throws ConfigException naming the step when $expr is blank, not valid UTF-8, has a NUL or
     *                         starts with ${, or $name is blank, not valid UTF-8 or already used by
     *                         another check in the step; nothing is changed then
     */
    public function assert(string $expr, string $name, OnFail $onFail = OnFail::Record): self
    {
        $this->checkExpression('assert() expr', $expr);
        $this->checkUtf8('assert', 'name', $name);
        if (Blank::is($name)) {
            throw new ConfigException($this->prefix() . 'assert() name is blank; pass the name the check has in the result');
        }

        return $this->addCheck('assert', new Check('assert', null, 'expr', $expr, $name, $onFail));
    }

    /**
     * Sets the pause after this step, instead of the scenario's `thinkTime()`: a duration, or a range
     * 'MIN-MAX' for a random pause between the two. For almost no pause, write '1ms'. A later call
     * replaces it.
     *
     * Example: $step->thinkTime('1s-3s')
     * Example: $step->thinkTime(Duration::seconds(1), Duration::seconds(3))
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
     * Sets pass/fail limits (thresholds) for this step alone. An empty list clears them; a later call
     * replaces them. Iteration metrics, such as `iterations` and `iteration_duration`, belong on the test
     * or a scenario.
     *
     * Example: $step->thresholds(['p95 < 300ms', 'check_rate > 99.5%'])
     * Example: $step->thresholds([Threshold::p95(below: '500ms'), Threshold::errorRate(below: '1%')->abortOnFail()])
     *
     * @param array<array-key, mixed> $thresholds A list of limits, each a string or a `Threshold`.
     *
     * @throws ConfigException when an entry is not a string or a `Threshold`, is written wrong, such as
     *                         `'p95 500ms'`, or uses an iteration metric, `bytes_sent` or
     *                         `bytes_received`. The message names the entry, such as `thresholds[0]`.
     */
    public function thresholds(array $thresholds): self
    {
        try {
            $this->thresholds = ThresholdsArgument::check($thresholds, step: true);
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * Sets whether this step follows redirects, overriding `http(followRedirects:, maxRedirects:)` for
     * it. Without this call, redirects are followed, unless `http(followRedirects: false)` is set. With
     * false, checks and extractors see the 3xx response and its Location header. Without a status check,
     * that redirect counts as a success. A later call replaces both values.
     *
     * Example: $step->get('/old-link')->followRedirects(false)->checkStatus(301)
     * Example: $step->get('/login')->followRedirects(true, max: 3)
     *
     * @param int|null $max Most redirects the request follows, 1 or more; a request that needs more fails
     *                      with too_many_redirects. Null keeps the test's maxRedirects. There is no max
     *                      0: use `followRedirects(false)`.
     *
     * @throws ConfigException when $max is below 1, or is given with $follow false
     */
    public function followRedirects(bool $follow = true, ?int $max = null): static
    {
        if ($max !== null && $max < 1) {
            throw new ConfigException($this->prefix() . sprintf(
                'followRedirects() max must be 1 or more, got %d; to stop following redirects, use followRedirects(false)',
                $max
            ));
        }
        if ($max !== null && ! $follow) {
            throw new ConfigException($this->prefix()
                . 'followRedirects() max only applies when the step follows redirects; leave max out with followRedirects(false)');
        }
        $this->followRedirects = $follow;
        $this->maxRedirects = $max;

        return $this;
    }

    /**
     * Runs this step only on each virtual user's first iteration of the scenario, e.g. a login.
     * A step that fails, or misses a value it extracts, runs again on the next iteration.
     *
     * Every iteration starts as a new visitor: no cookies, and no extracted values except those of
     * runOnce() scenarios. A scenario with a oncePerVu() step keeps more, for each virtual user: all
     * its cookies, and the variables its oncePerVu() steps extract, with their newest value. So a user
     * who logged in once stays logged in. Its other extracted values still start unset, and other
     * scenarios see nothing it keeps.
     *
     * The scenario needs at least one step without oncePerVu(). Without one, toArray(), run() and cloud()
     * throw. They also throw in a runOnce() or teardown() scenario, and on a step inside a step group.
     *
     * Example: $scenario->step('Login')->post('/login')->json(['email' => '${email}'])->extractJson('token', 'token', required: true)->oncePerVu()
     */
    public function oncePerVu(): static
    {
        $this->oncePerVu = true;

        return $this;
    }

    /**
     * Skips this step when the expression $expr is true. It is evaluated before the request is
     * built, so a skipped step sends nothing; StepResult::$skipped counts it. It can't be used with
     * onlyIf(). A later call replaces it. To log in once per virtual user use oncePerVu(), not
     * skipIf('token != ""'): the token is unset again in every iteration, so the login would run
     * each time.
     *
     * $expr is an expr-lang expression (https://expr-lang.org), not PHP, written without ${...}. It
     * goes to the engine as given; the engine checks the syntax before the first request. It reads:
     * - data columns, extracted values, vars() and forEach() variables, by name. A name with a '-'
     *   can't be read: '-' is minus.
     * - status, of the iteration's previous request: 0 when there was none or it got no response.
     * - iteration (from 0), vu_id (from 1; 0 in a runOnce() or teardown() scenario) and scenario.
     *
     * Values from extractJson(), and forEach() elements taken from them, keep their JSON type. Other
     * variables are text, or a list of text with Pick::All. One that is not set or not found is "". Text
     * never equals a number: `qty == 0` is false and `qty > 0` is an error, so write `int(qty) > 0`, an
     * error for "" or other text that is not a whole number. An error, or a result that is not true or
     * false, is a failed request and the step sends nothing.
     *
     * A name that you misspell is "" too, and that is not an error. The step can then be skipped every
     * time while the result stays Passed. `StepResult::$skipped` shows how often it was skipped.
     *
     * A data column, extracted value or forEach() variable named like a built-in hides it: after
     * extractJson('status', 'state'), status is the extracted value. A vars() entry does not.
     *
     * Example: $scenario->step('Add to cart')->skipIf('len(ids) == 0')->post('/cart')
     *
     * @throws ConfigException naming the step when $expr is blank, not valid UTF-8, has a NUL or
     *                         starts with ${, or onlyIf() was called; nothing is changed then
     */
    public function skipIf(string $expr): static
    {
        if ($this->onlyIf !== null) {
            throw new ConfigException($this->prefix() . 'skipIf() cannot be combined with onlyIf(); use one of them');
        }
        $this->checkExpression('skipIf() expression', $expr);
        $this->skipIf = $expr;

        return $this;
    }

    /**
     * Runs this step only when the expression $expr is true, and skips it otherwise, as skipIf()
     * does; the expression reads the same names and fails the request in the same cases. It can't be
     * used with skipIf(). A later call replaces it. To log in once per virtual user use oncePerVu(),
     * not onlyIf('iteration == 0'): the later iterations would be logged out.
     *
     * Example: $scenario->step('Invoices')->onlyIf('plan == "paid"')->get('/invoices')
     *
     * @throws ConfigException naming the step when $expr is blank, not valid UTF-8, has a NUL or
     *                         starts with ${, or skipIf() was called; nothing is changed then
     */
    public function onlyIf(string $expr): static
    {
        if ($this->skipIf !== null) {
            throw new ConfigException($this->prefix() . 'onlyIf() cannot be combined with skipIf(); use one of them');
        }
        $this->checkExpression('onlyIf() expression', $expr);
        $this->onlyIf = $expr;

        return $this;
    }

    /**
     * Runs this step again until the expression $until is true, at most $max times. $until is
     * evaluated after each run. It is written as in skipIf() and reads the same names, with this
     * step's own status and extracted values. The step's think time, or else the scenario's, follows
     * each run; without one the runs follow each other at once.
     *
     * Reaching $max with $until still false counts the last request as failed and makes the result
     * Failed. An $until that can't be evaluated, or is not true or false, ends the loop at once and
     * does the same. Both fail repeat_max, a check the engine adds to the step, which passes when
     * $until became true: it is in Result::$checks, and in Result::failures() when it failed. A value
     * the response does not have yet is "", which can't be compared with a number: check that it is
     * there first, as the second example does.
     *
     * It can't be used with forEach(). In a runOnce() or teardown() scenario, or on a step inside a
     * step group, toArray(), run() and cloud() throw. A later call replaces it. To repeat several
     * steps together, use Steps::repeat().
     *
     * Example: $scenario->step('Wait for order')->get('/order')->extractJson('state', 'status')->repeat(until: 'state == "ready"', max: 20)->thinkTime('1s')
     * Example: $scenario->step('Wait for job')->get('/job')->extractJson('progress', 'progress')->repeat(until: 'progress != "" && progress >= 100', max: 20)->thinkTime('1s')
     *
     * @param int $max Most runs, from 1 to 1000.
     *
     * @throws ConfigException naming the step when $until is blank, not valid UTF-8, has a NUL or
     *                         starts with ${, $max is not from 1 to 1000, or forEach() was called;
     *                         nothing is changed then
     */
    public function repeat(string $until, int $max): static
    {
        if ($this->forEach !== null) {
            throw new ConfigException($this->prefix() . 'repeat() cannot be combined with forEach(); use one of them');
        }

        try {
            $this->repeat = Repeat::check($until, $max);
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * Runs this step once for each element of a list, with the element in ${$var}. The list is a variable
     * such as one extractJson() gets with `pick: Pick::All`. At most 1000 elements run. A longer list
     * gives no error: the rest is left out.
     *
     * An empty list runs nothing and is not a failure. The same goes for "", which an extractor that
     * found nothing sets: give the extractor `required: true` to make the result Failed then. A variable
     * with no value in this iteration, or with any other value that is not a list, is a failed request.
     *
     * It can't be used with repeat(). In a runOnce() or teardown() scenario, or on a step inside a
     * step group, toArray(), run() and cloud() throw. A later call replaces it.
     *
     * Example: $scenario->step('Product')->forEach('id', in: '${ids}')->get('/products/${id}')
     *
     * @param string $var The variable that holds the element: ASCII letters, digits and '_', not
     *                    starting with a digit, and not 'env' or 'fake'. A name that a step of the
     *                    scenario extracts, or that is in the test's or the scenario's vars(), is
     *                    refused by toArray(), run() and cloud().
     * @param string $in The list: exactly one ${name} reference, to another variable than $var.
     *
     * @throws ConfigException naming the step when $var or $in is not as described, or repeat() was
     *                         called; nothing is changed then
     */
    public function forEach(string $var, string $in): static
    {
        if ($this->repeat !== null) {
            throw new ConfigException($this->prefix() . 'forEach() cannot be combined with repeat(); use one of them');
        }
        if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $var) !== 1) {
            throw new ConfigException($this->prefix() . sprintf(
                "forEach() var %s is not a name an expression can read; use ASCII letters, digits and '_', not starting with a digit",
                Check::quoteShort($var)
            ));
        }
        if (Vars::isReserved($var)) {
            throw new ConfigException($this->prefix() . sprintf(
                "forEach() var '%s' is reserved for the \${env.NAME} and \${fake.NAME} built-ins; use another name",
                $var
            ));
        }
        if (preg_match('/\A\$\{([a-zA-Z0-9_-]+)\}\z/', $in, $match) !== 1) {
            throw new ConfigException($this->prefix() . "forEach() in must be exactly one \${name} reference to a list, such as '\${ids}'");
        }
        if (Vars::isReserved($match[1])) {
            throw new ConfigException($this->prefix() . sprintf(
                "forEach() in reads '%s', which is reserved for the \${env.NAME} and \${fake.NAME} built-ins and is never a list",
                $match[1]
            ));
        }
        if ($match[1] === $var) {
            throw new ConfigException($this->prefix() . sprintf(
                "forEach() in reads '%s', the variable var sets; use another name for var",
                $var
            ));
        }
        $this->forEach = ['var' => $var, 'in' => $in];

        return $this;
    }

    /**
     * Sets the most time for the whole request, redirects and the body included, overriding
     * `http(timeout:)` for this step. A request that takes longer fails. A later call replaces it.
     * Without it, `http(timeout:)` applies, 30 seconds by default.
     *
     * Example: $step->get('/search?q=shoes')->timeout('2s')
     *
     * @throws ConfigException naming the step when the value is not a duration greater than zero
     */
    public function timeout(Duration|string $timeout): static
    {
        try {
            $this->request->setTimeout(DurationArgument::positive('timeout()', $timeout));
        } catch (VoltTestException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * Sets whether this step reads and drops its response body without keeping it, overriding
     * `http(discardBodies:)` for it: false keeps the body. A later call replaces it.
     *
     * true can't be used on a step that reads the body: a checkBodyEquals(), checkBodyContains(),
     * checkBodyNotContains(), checkBodyMatches(), checkJson*() or checkHtml*() check, an assert(),
     * or an extractJson(), extractRegex() or extractHtml() extractor. checkBodySize() and
     * checkBodyEmpty() still work.
     *
     * Example: $scenario->step('Download')->get('/report.pdf')->discardBody()->checkStatus(200)
     * Example: $step->get('/cart')->discardBody(false)
     */
    public function discardBody(bool $discard = true): static
    {
        $this->discardBody = $discard;

        return $this;
    }

    /**
     * Sets cookies this step's request sends, by name, as VoltTest::cookies() does: one of the
     * same name replaces the scenario's or the test's. Later steps don't send them. A later call
     * replaces them, and an empty array removes them.
     *
     * Example: $step->get('/account')->cookies(['session' => '${session_id}'])
     *
     * @param array<array-key, mixed> $cookies Values by cookie name, as VoltTest::cookies() takes them.
     *
     * @throws ConfigException naming the step and the cookie, never its value, when a name is not
     *                         a cookie name, or a value is not a string, is not valid UTF-8 or holds a
     *                         CR, LF or NUL; nothing is changed then
     */
    public function cookies(#[\SensitiveParameter] array $cookies): static
    {
        try {
            $this->cookies = Cookies::check($cookies, 'cookies()');
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * Drops the cookies this scenario kept from earlier responses before this step's request. The
     * cookies set with cookies() are still sent, and other scenarios keep theirs.
     *
     * Every iteration starts without cookies, except in a scenario with a oncePerVu() step. There, call
     * this on a login that runs in every iteration, so that it starts logged out. Don't use it after a
     * oncePerVu() login: that login doesn't run again.
     *
     * toArray(), run() and cloud() throw when the scenario has `cookies(false)`, which keeps none.
     *
     * Example: $scenario->step('Log in again')->post('/login')->clearCookies()
     */
    public function clearCookies(): static
    {
        $this->clearCookies = true;

        return $this;
    }

    /**
     * Marks the response as binary, such as an image or a PDF. It only changes the log of
     * `http(debug: true)`, which run() doesn't show. It can't be used with checkJson*() or checkHtml*()
     * checks or an extractJson() or extractHtml() extractor, which read the body as text: toArray(),
     * run() and cloud() throw.
     *
     * Example: $scenario->step('Invoice')->get('/invoices/42.pdf')->binaryResponse()->checkBodyContains('%PDF-')
     */
    public function binaryResponse(): static
    {
        $this->binaryResponse = true;

        return $this;
    }

    /**
     * The step definition: its request, its checks, the values it extracts and its other settings. Keys
     * that are not set are left out.
     *
     * Example: print_r($step->toArray());
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when get(), post() or another request method was never called,
     *                         discardBody() is set on a step that reads the body, binaryResponse() is set
     *                         on a step with a json or html check or extractor, or a Content-Type header
     *                         is set with multipart()
     */
    public function toArray(): array
    {
        // Here, so the order of binaryResponse() and the checks does not matter.
        if ($this->binaryResponse) {
            $reader = $this->textReader();
            if ($reader !== null) {
                throw new ConfigException($this->prefix() . sprintf(
                    'binaryResponse() cannot be combined with %s, which reads the body as text; remove one of them',
                    $reader
                ));
            }
        }
        // Here, so the order of discardBody() and the checks does not matter.
        if ($this->discardBody === true) {
            $reader = $this->bodyReader();
            if ($reader !== null) {
                throw new ConfigException($this->prefix() . sprintf(
                    'discardBody() cannot be combined with %s, which reads the response body; remove one of them',
                    $reader
                ));
            }
        }
        $array = [
            'name' => $this->name,
            'request' => $this->request->toArray(),
        ];
        if ($this->extracts !== []) {
            $array['extract'] = array_map(static fn (Extract $extract): array => $extract->toArray(), $this->extracts);
        }
        if ($this->checks !== []) {
            $array['checks'] = array_map(static fn (Check $check): array => $check->toArray(), $this->checks);
        }
        if ($this->thinkTime !== null) {
            $array['think_time'] = $this->thinkTime;
        }
        if ($this->thresholds !== []) {
            $array['thresholds'] = $this->thresholds;
        }
        if ($this->followRedirects !== null) {
            $array['follow_redirects'] = $this->followRedirects;
        }
        if ($this->maxRedirects !== null) {
            $array['max_redirects'] = $this->maxRedirects;
        }
        if ($this->oncePerVu) {
            $array['once_per_vu'] = true;
        }
        if ($this->discardBody !== null) {
            $array['discard_body'] = $this->discardBody;
        }
        if ($this->binaryResponse) {
            $array['response_type'] = 'binary';
        }
        if ($this->cookies !== []) {
            // An object even when every name is numeric, e.g. "1".
            $array['cookies'] = (object) $this->cookies;
        }
        if ($this->clearCookies) {
            $array['clear_cookies'] = true;
        }
        if ($this->skipIf !== null) {
            $array['skip_if'] = $this->skipIf;
        }
        if ($this->onlyIf !== null) {
            $array['only_if'] = $this->onlyIf;
        }
        if ($this->repeat !== null) {
            $array['repeat'] = $this->repeat;
        }
        if ($this->forEach !== null) {
            $array['foreach'] = $this->forEach;
        }

        return $array;
    }

    /**
     * The step name, as passed to the constructor.
     *
     * @internal
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Whether oncePerVu() was called.
     *
     * @internal
     */
    public function isOncePerVu(): bool
    {
        return $this->oncePerVu;
    }

    /**
     * Whether clearCookies() was called.
     *
     * @internal
     */
    public function clearsCookies(): bool
    {
        return $this->clearCookies;
    }

    /**
     * Whether repeat() was called.
     *
     * @internal
     */
    public function isRepeated(): bool
    {
        return $this->repeat !== null;
    }

    /**
     * The variable forEach() sets, or null when it was not called.
     *
     * @internal
     */
    public function forEachVar(): ?string
    {
        return $this->forEach['var'] ?? null;
    }

    /**
     * The names of the variables the step's extractors set.
     *
     * @internal
     *
     * @return list<string>
     */
    public function variableNames(): array
    {
        return array_map(static fn (Extract $extract): string => $extract->variable(), $this->extracts);
    }

    /**
     * The multipart files given by path, as written, by form field name.
     *
     * @internal
     *
     * @return array<string, string>
     */
    public function filePaths(): array
    {
        return $this->request->filePaths();
    }

    /**
     * The step name and its URL, without its secrets, when the URL is a path that needs
     * VoltTest::target(), else null.
     *
     * @internal
     *
     * @return array{string, string}|null
     */
    public function relativeUrl(): ?array
    {
        $url = $this->request->relativeUrl();

        return $url === null ? null : [$this->name, Address::shown($url)];
    }

    /**
     * The first check or extractor that reads the response body, as contract Step.ReadsBody()
     * decides, e.g. "checks[0] (a body check with contains)"; null when none does. An assert always
     * counts, as its expression may read the body. Labels are left out: they can hold a value.
     */
    private function bodyReader(): ?string
    {
        foreach ($this->checks as $k => $check) {
            $type = $check->type();
            if ($type === 'json' || $type === 'html' || $type === 'assert') {
                return sprintf('checks[%d] (%s check)', $k, self::article($type));
            }
            if ($type === 'body' && in_array($check->operator(), ['equals', 'contains', 'not_contains', 'matches'], true)) {
                return sprintf('checks[%d] (a body check with %s)', $k, $check->operator());
            }
        }
        foreach ($this->extracts as $k => $extract) {
            $type = $extract->type();
            if ($type === 'json' || $type === 'regex' || $type === 'html') {
                return sprintf('extract[%d] (%s extractor)', $k, self::article($type));
            }
        }

        return null;
    }

    /**
     * The first json or html check or extractor, which a binary response refuses, as bodyReader()
     * names it; null when there is none.
     */
    private function textReader(): ?string
    {
        foreach ($this->checks as $k => $check) {
            $type = $check->type();
            if ($type === 'json' || $type === 'html') {
                return sprintf('checks[%d] (%s check)', $k, self::article($type));
            }
        }
        foreach ($this->extracts as $k => $extract) {
            $type = $extract->type();
            if ($type === 'json' || $type === 'html') {
                return sprintf('extract[%d] (%s extractor)', $k, self::article($type));
            }
        }

        return null;
    }

    /**
     * @throws ConfigException naming the step when a multipart field or file name has a CR, LF, NUL
     *                         or ${...}
     */
    private function checkPartName(string $kind, string $name): void
    {
        if (strpbrk($name, "\r\n\0") !== false) {
            throw new ConfigException($this->prefix() . sprintf('multipart() %s name must not contain a line break (CR or LF) or NUL', $kind));
        }
        $this->checkFixed('multipart', $kind === 'file' ? 'field name of a file' : 'field name', $name, 'use a fixed name');
    }

    private static function article(string $type): string
    {
        return ($type === 'html' || str_contains('aeiou', $type[0] ?? 'x') ? 'an ' : 'a ') . $type;
    }

    /**
     * @throws InvalidRequestValidationException when the URL is not accepted, or the method can't have the body already set
     * @throws ConfigException when the verb got more than the URL
     */
    private function verb(string $method, #[\SensitiveParameter] string $url, int $argumentCount): self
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
     *                         \stdClass, or a key in it has a ${...}, or when the body nests more
     *                         than MAX_JSON_DEPTH levels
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
                $this->checkFixed('json', 'key in ' . $path, (string) $key, 'write the body as a JSON string, such as json(\'{"items":{"${id}":2}}\')');
                $this->checkJsonValue($child, $path . '[' . var_export($key, true) . ']', $depth + 1);
            }
        }
    }

    /**
     * Adds $check after refusing a blank or invalid UTF-8 name, or a label another check or a
     * required extractor in the step already has. Strings are checked for UTF-8 first, because a
     * /u regex fails on it.
     *
     * @throws ConfigException naming the step and $method
     */
    private function addCheck(string $method, #[\SensitiveParameter] Check $check): self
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
                    Check::quoteShort(Address::inText($label)),
                    $k
                ));
            }
        }
        foreach ($this->extracts as $k => $extract) {
            if ($extract->required() && $extract->label() === $label) {
                throw new ConfigException($this->prefix() . sprintf(
                    '%s(): the label %s is already used by extract[%d]; set a name: that is unique in the step',
                    $method,
                    Check::quoteShort($label),
                    $k
                ));
            }
        }
        $this->checks[] = $check;

        return $this;
    }

    /**
     * Adds $extract. A required extractor is a check labelled "extract <variable>", so that label
     * must not be used by a check or another required extractor; labels are compared exactly.
     *
     * @throws ConfigException naming the step and $method when onFail: is given without
     *                         required: true, or the label is already used
     */
    private function addExtract(string $method, Extract $extract): self
    {
        if ($extract->onFail() !== null && ! $extract->required()) {
            throw new ConfigException($this->prefix() . $method . '() onFail: only applies with required: true');
        }
        if ($extract->required()) {
            $label = $extract->label();
            foreach ($this->checks as $k => $check) {
                if ($check->label() === $label) {
                    throw new ConfigException($this->prefix() . sprintf(
                        '%s(): the label %s is already used by checks[%d]; give that check another name',
                        $method,
                        Check::quoteShort($label),
                        $k
                    ));
                }
            }
            foreach ($this->extracts as $k => $existing) {
                if ($existing->required() && $existing->label() === $label) {
                    throw new ConfigException($this->prefix() . sprintf(
                        '%s(): the label %s is already used by extract[%d]; a step can have one required extractor per variable',
                        $method,
                        Check::quoteShort($label),
                        $k
                    ));
                }
            }
        }
        $this->extracts[] = $extract;

        return $this;
    }

    /**
     * @throws ConfigException naming the step and $method when $variable is blank or not valid UTF-8
     */
    private function extractVariable(string $method, string $variable): void
    {
        $this->checkUtf8($method, 'variable', $variable);
        if (Blank::is($variable)) {
            throw new ConfigException($this->prefix() . sprintf('%s() variable is blank; pass the name later steps read as ${name}', $method));
        }
    }

    /**
     * @throws ConfigException naming the step and $method when $value is not valid UTF-8
     */
    private function checkUtf8(string $method, string $argument, #[\SensitiveParameter] string $value): void
    {
        if (preg_match('//u', $value) !== 1) {
            throw new ConfigException($this->prefix() . sprintf('%s() %s must be valid UTF-8', $method, $argument));
        }
    }

    /**
     * Refuses a ${...} where the engine uses $text as written: the test would send or look for that
     * text and give a wrong result without an error.
     *
     * @throws ConfigException naming the step and $method, with $instead behind it
     */
    private function checkFixed(string $method, string $what, string $text, string $instead): void
    {
        if (str_contains($text, '${')) {
            throw new ConfigException($this->prefix() . sprintf(
                "%s() %s can't hold \${...}, because it is used as written, got %s; %s",
                $method,
                $what,
                Check::quoteShort($text),
                $instead
            ));
        }
    }

    /**
     * @param string $what How the message names the expression, which it never repeats.
     *
     * @throws ConfigException naming the step and $what when Expression::check() refuses $expr
     */
    private function checkExpression(string $what, string $expr): void
    {
        try {
            Expression::check($what, $expr);
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Refuses '', which is in every value, or for not_contains and matches means no operator.
     *
     * @throws ConfigException naming the step and $method when $value is empty or not valid UTF-8
     */
    private function checkNotEmpty(string $method, string $argument, #[\SensitiveParameter] string $value): void
    {
        $this->checkUtf8($method, $argument, $value);
        if ($value === '') {
            throw new ConfigException($this->prefix() . sprintf('%s() %s must not be empty', $method, $argument));
        }
    }

    /**
     * @throws ConfigException naming the step and $method when $path has a ${...} or is not a supported
     *                         path
     */
    private function jsonPath(string $method, string $path, bool $extract = false): string
    {
        $this->checkUtf8($method, 'path', $path);
        $this->checkFixed($method, 'path', $path, 'use a fixed path');

        try {
            return JsonPath::normalize($method, $path, $extract);
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }
    }

    /**
     * The expected value of a json equals or contains check. null is in the type only so it can
     * get this message rather than PHP's TypeError.
     *
     * @throws ConfigException naming the step and $method when $value is null, not finite, a
     *                         whole float a float can't hold exactly, or invalid UTF-8
     */
    private function jsonScalar(string $method, string $path, #[\SensitiveParameter] string|int|float|bool|JsonNumber|null $value): string|int|float|bool|JsonNumber
    {
        if ($value === null) {
            if ($method === 'checkJson') {
                $hint = sprintf("; to check for a JSON null, use checkJsonType(path: %s, type: 'null')", Check::quoteShort($path));
            } else {
                // A null never equals, so contains can't find one. Name path[0] only when the SDK
                // takes it and the message can quote it in full.
                $element = $path . '[0]';
                $element = JsonPath::isValid(str_starts_with($element, '$.') ? $element : '$.' . $element)
                    && strlen($element) <= Check::MAX_LABEL_BYTES
                    ? sprintf("checkJsonType(path: %s, type: 'null')", Check::quoteShort($element))
                    : "checkJsonType() with its path and type: 'null'";
                $hint = ', which no list element equals; to check that one element is null, use ' . $element;
            }

            throw new ConfigException($this->prefix() . sprintf("%s() value can't be null%s", $method, $hint));
        }
        if (is_string($value)) {
            $this->checkUtf8($method, 'value', $value);
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new ConfigException($this->prefix() . sprintf('%s() value must be a finite number, got %s', $method, var_export($value, true)));
            }
            // From 2^53 a float can't hold every whole number, so the digits written may not be the intended ones.
            if (abs($value) >= 2 ** 53) {
                throw new ConfigException($this->prefix() . sprintf(
                    "%s() value %s is a whole number too large for a float to hold exactly; pass its digits as new JsonNumber('...')",
                    $method,
                    DefinitionJson::encode($value)
                ));
            }
        }

        return $value;
    }

    /**
     * CSS is not checked here; the engine compiles the selector before the first request.
     *
     * @throws ConfigException naming the step and $method when $selector is blank, has a ${...} or
     *                         is not valid UTF-8
     */
    private function cssSelector(string $method, string $selector): string
    {
        $this->checkUtf8($method, 'selector', $selector);
        $this->checkFixed($method, 'selector', $selector, $method === 'extractHtml'
            ? 'use a fixed selector'
            : 'use a fixed selector, or look for the text with $step->assert("body contains (\'cart[\' + id + \'][qty]\')", name: \'...\')');
        if (Blank::is($selector)) {
            throw new ConfigException($this->prefix() . sprintf('%s() selector is blank; pass a CSS selector such as "h1"', $method));
        }

        return $selector;
    }

    /**
     * @throws ConfigException naming the step and $method when $header is blank, not valid UTF-8
     *                         or not a header name
     */
    private function headerName(string $method, string $header): string
    {
        return $this->token($method, 'header', $header, 'Content-Type');
    }

    /**
     * Checks a header or cookie name: HTTP token characters only, the rule header() also uses. A
     * name with other characters could never match.
     *
     * @param string $argument 'header' or 'cookie'
     *
     * @throws ConfigException naming the step and $method when $value is blank, not valid UTF-8 or
     *                         not a token
     */
    private function token(string $method, string $argument, string $value, string $example): string
    {
        $this->checkUtf8($method, $argument, $value);
        if (Blank::is($value)) {
            throw new ConfigException($this->prefix() . sprintf('%s() %s is blank; pass a %s name such as "%s"', $method, $argument, $argument, $example));
        }
        if (preg_match('/\A[a-zA-Z0-9\'`#$%&*+.^_|~!-]+\z/', $value) !== 1) {
            throw new ConfigException($this->prefix() . sprintf(
                "%s() %s %s is not a %s name; use letters, digits and !#\$%%&'*+-.^_`|~ only",
                $method,
                $argument,
                Check::quoteShort($value),
                $argument
            ));
        }

        return $value;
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
