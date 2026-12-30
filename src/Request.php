<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\InvalidRequestValidationException;

/**
 * The request of one step. Build it with the Step methods.
 *
 * @internal
 */
final class Request
{
    private const METHODS = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS'];

    private const METHODS_WITHOUT_BODY = ['GET', 'HEAD', 'OPTIONS'];

    // Null until a verb is called.
    private ?string $method = null;

    private string $url = '';

    /** @var array<string, string|non-empty-list<string>> A list is sent once per value, in order. */
    private array $headers = [];

    // Null until a body method is called; a body of '' or '0' is still a body. 'binary' is
    // binaryBody(), written as body_base64 without a body_type.
    private ?string $bodyType = null;

    private string $body = '';

    /** @var array<array-key, mixed>|\stdClass */
    private array|\stdClass $bodyJson = [];

    /** @var array<string, string> */
    private array $fields = [];

    /** @var array<string, File> Multipart files by form field name. */
    private array $files = [];

    // binaryBody()'s bytes as standard base64.
    private string $bodyBase64 = '';

    // The Content-Type json(string), body() or binaryBody() sends; a Content-Type header replaces it.
    private ?string $contentType = null;

    // request.timeout, checked by the caller; null means http_timeout applies.
    private ?string $timeout = null;

    public function __construct(private readonly string $stepName)
    {
    }

    /**
     * @throws InvalidRequestValidationException when the method or URL is not accepted, or a body
     *                                           is already set and the method can't have one
     */
    public function setMethod(string $method, #[\SensitiveParameter] string $url): self
    {
        $method = strtoupper($method);
        if (! in_array($method, self::METHODS, true)) {
            throw new InvalidRequestValidationException($this->prefix() . sprintf("'%s' is not an HTTP method the SDK supports", $method));
        }
        $problem = self::urlProblem($url);
        if ($problem !== null) {
            throw new InvalidRequestValidationException($this->prefix() . sprintf(
                "the URL %s, got '%s'%s",
                $problem,
                Address::shown($url),
                Address::advice($url)
            ));
        }
        if ($this->bodyType !== null && in_array($method, self::METHODS_WITHOUT_BODY, true)) {
            throw new InvalidRequestValidationException($this->prefix() . sprintf(
                '%s() can\'t be used after a body method (json(), form(), body(), multipart() or binaryBody()): a %s request has no body',
                strtolower($method),
                $method
            ));
        }
        $this->method = $method;
        $this->url = $url;

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException when the method can't have a body, or the content
     *                                           type is blank or has a line break
     */
    public function setRawBody(string $body, string $contentType): self
    {
        $this->checkMethodTakesBody();
        if (trim($contentType) === '') {
            throw new InvalidRequestValidationException($this->prefix() . "the content type must not be blank; pass one such as 'application/xml'");
        }
        $this->checkHeaderValue($contentType);
        $this->setBodyType('raw');
        $this->body = $body;
        $this->contentType = $contentType;

        return $this;
    }

    /**
     * @throws InvalidRequestValidationException when the method can't have a body, or the content
     *                                           type is blank or has a line break
     */
    public function setBinaryBody(#[\SensitiveParameter] string $bytes, string $contentType): self
    {
        $this->checkMethodTakesBody();
        if (trim($contentType) === '') {
            throw new InvalidRequestValidationException($this->prefix() . "the content type must not be blank; pass one such as 'image/png'");
        }
        $this->checkHeaderValue($contentType);
        $this->setBodyType('binary');
        $this->bodyBase64 = base64_encode($bytes);
        $this->contentType = $contentType;

        return $this;
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, File> $files checked by the caller
     *
     * @throws InvalidRequestValidationException when the method can't have a body
     */
    public function setMultipartBody(array $fields, array $files): self
    {
        $this->checkMethodTakesBody();
        $this->setBodyType('multipart');
        $this->fields = $fields;
        $this->files = $files;

        return $this;
    }

    /**
     * The multipart files given by path, as written, by form field name.
     *
     * @return array<string, string>
     */
    public function filePaths(): array
    {
        $paths = [];
        foreach ($this->files as $name => $file) {
            $path = $file->localPath();
            if ($path !== null) {
                $paths[(string) $name] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param array<array-key, mixed>|\stdClass $body checked by the caller
     *
     * @throws InvalidRequestValidationException when the method can't have a body
     */
    public function setJsonBody(array|\stdClass $body): self
    {
        $this->checkMethodTakesBody();
        $this->setBodyType('json');
        $this->bodyJson = $body;

        return $this;
    }

    /**
     * @param array<string, string> $fields
     *
     * @throws InvalidRequestValidationException when the method can't have a body
     */
    public function setFormBody(array $fields): self
    {
        $this->checkMethodTakesBody();
        $this->setBodyType('form');
        $this->fields = $fields;

        return $this;
    }

    /**
     * Sets a header, replacing one whose name matches in any case. A list of values sends the
     * header once per value, in order.
     *
     * @param string|array<array-key, mixed> $value a string, or a non-empty list of strings
     *
     * @throws InvalidRequestValidationException when the name is not a header name, the value is
     *                                           not a string or a non-empty list of strings, a
     *                                           value has a line break, or a Host header has more
     *                                           than one value
     */
    public function addHeader(string $name, #[\SensitiveParameter] string|array $value): self
    {
        // RFC 7230 token characters; \z, as $ would also accept a trailing newline.
        if (! preg_match('/\A[a-zA-Z0-9\'`#$%&*+.^_|~!-]+\z/', $name)) {
            throw new InvalidRequestValidationException($this->prefix()
                . 'Invalid header name. Header names should only contain printable US-ASCII characters except delimiters');
        }
        if (is_array($value)) {
            $value = $this->headerValues($name, $value);
        } else {
            $this->checkHeaderValue($value);
        }
        foreach (array_keys($this->headers) as $existing) {
            if (strcasecmp((string) $existing, $name) === 0) {
                unset($this->headers[$existing]);
            }
        }
        $this->headers[$name] = $value;

        return $this;
    }

    public function setTimeout(string $timeout): self
    {
        $this->timeout = $timeout;

        return $this;
    }

    /**
     * The URL when it is a path that needs target(), else null.
     */
    public function relativeUrl(): ?string
    {
        return str_starts_with($this->url, '/') && ! str_starts_with($this->url, '//') ? $this->url : null;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigException when no verb was called, or a Content-Type header is set with multipart()
     */
    public function toArray(): array
    {
        if ($this->method === null) {
            throw new ConfigException($this->prefix() . 'no request: call get(), post() or another verb with the URL');
        }
        // Here, so the order of header() and multipart() does not matter.
        if ($this->bodyType === 'multipart' && $this->hasHeader('Content-Type')) {
            throw new ConfigException($this->prefix()
                . "a Content-Type header can't be set with multipart(): the engine sets it, with the part boundary; remove the header");
        }
        $array = [
            'method' => $this->method,
            'url' => $this->url,
        ];
        $headers = $this->headers;
        if ($this->contentType !== null && ! $this->hasHeader('Content-Type')) {
            $headers['Content-Type'] = $this->contentType;
        }
        if ($headers !== []) {
            // An object even when every header name is numeric, e.g. "0".
            $array['headers'] = (object) $headers;
        }
        if ($this->bodyType !== null && $this->bodyType !== 'binary') {
            $array['body_type'] = $this->bodyType;
        }
        match ($this->bodyType) {
            'raw' => $array['body'] = $this->body,
            'json' => $array['body_json'] = $this->bodyJson,
            // An object even when it is empty or every field name is numeric.
            'form' => $array['fields'] = (object) $this->fields,
            'binary' => $array['body_base64'] = $this->bodyBase64,
            default => null,
        };
        if ($this->bodyType === 'multipart') {
            // Objects even when every name is numeric; an empty one is left out.
            if ($this->fields !== []) {
                $array['fields'] = (object) $this->fields;
            }
            if ($this->files !== []) {
                $array['files'] = (object) array_map(static fn (File $file): array => $file->toArray(), $this->files);
            }
        }
        if ($this->timeout !== null) {
            $array['timeout'] = $this->timeout;
        }

        return $array;
    }

    /**
     * Mirrors the contract's step URL rule, without the base_url part, which VoltTest checks.
     */
    private static function urlProblem(#[\SensitiveParameter] string $url): ?string
    {
        if ($url === '') {
            return "must not be empty; pass an absolute URL such as 'https://api.example.com/login', or a path such as '/login' with target()";
        }
        $lower = strtolower($url);
        foreach (['http://', 'https://'] as $scheme) {
            if (str_starts_with($lower, $scheme) && strlen($url) > strlen($scheme)) {
                return null;
            }
        }
        if (str_starts_with($url, '${')) {
            return null;
        }
        if (str_starts_with($url, '//')) {
            return "must not start with '//'; use an absolute URL or a path starting with a single '/'";
        }
        if (str_starts_with($url, '/')) {
            return null;
        }

        return "must be an absolute http(s) URL, start with \${...}, or be a path starting with '/'";
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return non-empty-list<string>
     *
     * @throws InvalidRequestValidationException when $values is not a non-empty list of strings,
     *                                           a value has a CR or LF, or $name is Host and there
     *                                           is more than one value
     */
    private function headerValues(string $name, #[\SensitiveParameter] array $values): array
    {
        if ($values === []) {
            throw new InvalidRequestValidationException($this->prefix() . sprintf(
                "header '%s' needs at least one value; pass a string, or a list of strings to send it once per value",
                $name
            ));
        }
        if (! array_is_list($values)) {
            throw new InvalidRequestValidationException($this->prefix() . sprintf(
                "header '%s' takes a string or a list of strings such as ['a', 'b'], not an array with keys",
                $name
            ));
        }
        foreach ($values as $i => $value) {
            if (! is_string($value)) {
                throw new InvalidRequestValidationException($this->prefix() . sprintf(
                    "header '%s' value [%d] must be a string, got %s",
                    $name,
                    $i,
                    get_debug_type($value)
                ));
            }
            $this->checkHeaderValue($value);
        }
        if (count($values) > 1 && strcasecmp($name, 'Host') === 0) {
            throw new InvalidRequestValidationException($this->prefix() . sprintf(
                'the Host header takes one value, got %d: a request has one Host',
                count($values)
            ));
        }

        return $values;
    }

    /**
     * @throws InvalidRequestValidationException when the value has a CR or LF
     */
    private function checkHeaderValue(#[\SensitiveParameter] string $value): void
    {
        if (preg_match('/[\r\n]/', $value)) {
            throw new InvalidRequestValidationException($this->prefix() . 'Header value cannot contain CR or LF characters');
        }
    }

    /**
     * @throws InvalidRequestValidationException when the method is GET, HEAD or OPTIONS
     */
    private function checkMethodTakesBody(): void
    {
        if ($this->method !== null && in_array($this->method, self::METHODS_WITHOUT_BODY, true)) {
            throw new InvalidRequestValidationException($this->prefix() . sprintf(
                'a %s request can\'t have a body; use post(), put(), patch() or delete() with json(), form(), body(), multipart() or binaryBody()',
                $this->method
            ));
        }
    }

    private function setBodyType(string $bodyType): void
    {
        $this->bodyType = $bodyType;
        $this->body = '';
        $this->bodyJson = [];
        $this->fields = [];
        $this->files = [];
        $this->bodyBase64 = '';
        $this->contentType = null;
    }

    private function hasHeader(string $name): bool
    {
        foreach (array_keys($this->headers) as $existing) {
            if (strcasecmp((string) $existing, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    private function prefix(): string
    {
        return sprintf("step '%s': ", $this->stepName);
    }
}
