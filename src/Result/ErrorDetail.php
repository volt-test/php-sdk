<?php

namespace VoltTest\Result;

/**
 * Failed requests that share one error text. The text can contain the request URL with its
 * query string, so take care before printing it in a shared log; describe() lines never
 * include it. The text can change in any 2.x version.
 *
 * Example: foreach ($result->errors as $error) { printf("%dx %s\n", $error->count, $error->message); }
 */
final readonly class ErrorDetail
{
    /**
     * @param string $type The text the engine groups these requests by, e.g.
     *                     "[Pay] GET https://shop.test/pay: http_500". Free-form, for people:
     *                     do not parse it.
     * @param string $message The error text, for display.
     * @param int $count Requests that failed with this error.
     */
    private function __construct(
        public string $type,
        public string $message,
        public int $count,
    ) {
    }

    /**
     * @param array<array-key, mixed> $error An entry of the result document's "errors", decoded.
     *
     * @internal
     */
    public static function fromArray(array $error): self
    {
        return new self(
            type: Fields::string($error, 'type') ?? '',
            message: Fields::string($error, 'message') ?? '',
            count: Fields::int($error, 'count'),
        );
    }
}
