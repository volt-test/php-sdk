<?php

namespace Tests\Support;

use RuntimeException;

/**
 * One visitor of a local app, to look at the app without the engine. It keeps cookies and follows
 * redirects, as a browser does.
 */
final class Visitor
{
    private readonly \CurlHandle $curl;

    public function __construct(private readonly string $baseUrl)
    {
        $this->curl = curl_init();
    }

    /**
     * @param list<string> $headers such as 'Accept: text/html'
     *
     * @return string the status and the body of the last page, such as "200 Welcome"
     */
    public function get(string $path, array $headers = []): string
    {
        return $this->send($path, [CURLOPT_HTTPHEADER => $headers]);
    }

    /**
     * @param string|array<string, string> $body a string is sent as JSON, an array as a form
     *
     * @return string the status and the body of the last page, such as "200 Welcome"
     */
    public function post(string $path, string|array $body): string
    {
        return $this->send($path, is_array($body)
            ? [CURLOPT_POSTFIELDS => http_build_query($body)]
            : [CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    }

    /**
     * @param array<int, mixed> $options
     */
    private function send(string $path, array $options): string
    {
        // reset() keeps the cookies. An empty COOKIEFILE turns them on without a file.
        curl_reset($this->curl);
        curl_setopt_array($this->curl, $options + [
            CURLOPT_URL => $this->baseUrl . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEFILE => '',
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($this->curl);
        if (! is_string($body)) {
            throw new RuntimeException("No answer from {$this->baseUrl}{$path}: " . curl_error($this->curl));
        }

        return curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE) . ' ' . $body;
    }
}
