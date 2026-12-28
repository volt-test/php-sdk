<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * The definition's tls object. client_cert, client_key and ca_cert each hold a file path or
 * inline PEM. No message, dump or trace argument holds a value: it can be a private key.
 *
 * @internal
 */
final readonly class Tls
{
    private const MIN_VERSIONS = ['1.0', '1.1', '1.2', '1.3'];

    // A value that contains this is inline PEM; any other value is a file path.
    private const PEM_BEGIN = '-----BEGIN';

    // The definition key of each argument, in the definition's field order.
    private const KEYS = ['minVersion' => 'min_version', 'clientCert' => 'client_cert', 'clientKey' => 'client_key', 'caCert' => 'ca_cert'];

    // Wrapped so that no dumper, var_export() or serialize() shows them.
    private ?\SensitiveParameterValue $clientCert;

    private ?\SensitiveParameterValue $clientKey;

    private function __construct(
        private bool $insecureSkipVerify,
        private ?string $minVersion,
        #[\SensitiveParameter]
        ?string $clientCert,
        #[\SensitiveParameter]
        ?string $clientKey,
        private ?string $caCert,
    ) {
        $this->clientCert = $clientCert === null ? null : new \SensitiveParameterValue($clientCert);
        $this->clientKey = $clientKey === null ? null : new \SensitiveParameterValue($clientKey);
    }

    /**
     * The options tls() was given, or null when it sets nothing.
     *
     * @throws ConfigException naming the argument when a value is not accepted
     */
    public static function fromArguments(
        bool $insecureSkipVerify,
        #[\SensitiveParameter]
        ?string $minVersion,
        #[\SensitiveParameter]
        ?string $clientCert,
        #[\SensitiveParameter]
        ?string $clientKey,
        #[\SensitiveParameter]
        ?string $caCert,
    ): ?self {
        return self::checked($insecureSkipVerify, $minVersion, $clientCert, $clientKey, $caCert, definition: false);
    }

    /**
     * The options of a definition's tls object, where "" and false mean not set, or null when it sets nothing.
     *
     * @param array{min_version?: string, client_cert?: string, client_key?: string, ca_cert?: string} $values
     *
     * @throws ConfigException naming tls.<key> when a value is not accepted
     */
    public static function fromDefinition(bool $insecureSkipVerify, #[\SensitiveParameter] array $values): ?self
    {
        $value = static fn (string $key): ?string => ($values[$key] ?? '') === '' ? null : $values[$key];

        return self::checked(
            $insecureSkipVerify,
            $value('min_version'),
            $value('client_cert'),
            $value('client_key'),
            $value('ca_cert'),
            definition: true,
        );
    }

    /**
     * The tls definition keys with each value as given.
     *
     * @return array{insecure_skip_verify?: true, min_version?: string, client_cert?: string, client_key?: string, ca_cert?: string}
     */
    public function toArray(): array
    {
        return $this->build($this->clientCert?->getValue(), $this->clientKey?->getValue(), $this->caCert);
    }

    /**
     * toArray() with each file path resolved to an absolute one, for a local engine run. A
     * relative path is resolved against the current directory; inline PEM is kept as given.
     *
     * @return array{insecure_skip_verify?: true, min_version?: string, client_cert?: string, client_key?: string, ca_cert?: string}
     *
     * @throws ConfigException naming tls.<key> when a file path is not an existing file
     */
    public function toRunArray(): array
    {
        return $this->build(
            self::resolved('client_cert', $this->clientCert?->getValue()),
            self::resolved('client_key', $this->clientKey?->getValue()),
            self::resolved('ca_cert', $this->caCert),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'insecureSkipVerify' => $this->insecureSkipVerify,
            'minVersion' => $this->minVersion,
            'clientCert' => $this->clientCert === null ? null : '(hidden)',
            'clientKey' => $this->clientKey === null ? null : '(hidden)',
            'caCert' => $this->caCert,
        ];
    }

    /**
     * @param bool $definition whether messages name the definition keys, for fromJson(), or tls()'s arguments
     *
     * @throws ConfigException naming the argument when a value is not accepted
     */
    private static function checked(
        bool $insecureSkipVerify,
        #[\SensitiveParameter]
        ?string $minVersion,
        #[\SensitiveParameter]
        ?string $clientCert,
        #[\SensitiveParameter]
        ?string $clientKey,
        #[\SensitiveParameter]
        ?string $caCert,
        bool $definition,
    ): ?self {
        $prefix = $definition ? 'fromJson(): tls.' : 'tls() ';
        $name = static fn (string $argument): string => $definition ? self::KEYS[$argument] : $argument;
        if ($minVersion !== null && ! in_array($minVersion, self::MIN_VERSIONS, true)) {
            throw new ConfigException($prefix . $name('minVersion') . " must be '1.0', '1.1', '1.2' or '1.3'; leave it out for the engine default of '1.2'");
        }
        foreach (['clientCert' => $clientCert, 'clientKey' => $clientKey, 'caCert' => $caCert] as $argument => $value) {
            if ($value === null) {
                continue;
            }
            // Go's strings.TrimSpace, which the definition format uses, also trims \f.
            if (trim($value, " \t\n\r\0\x0B\f") === '') {
                throw new ConfigException($prefix . $name($argument) . ' must not be blank: pass a file path or inline PEM, or leave it out');
            }
            if (! str_contains($value, self::PEM_BEGIN) && strpbrk($value, "\r\n") !== false) {
                throw new ConfigException($prefix . $name($argument) . ' must be a file path or inline PEM with a -----BEGIN line');
            }
        }
        if (($clientCert === null) !== ($clientKey === null)) {
            throw new ConfigException(sprintf(
                '%s%s and %s go together: mutual TLS needs the client certificate and its private key',
                $prefix,
                $name('clientCert'),
                $name('clientKey')
            ));
        }

        if (! $insecureSkipVerify && $minVersion === null && $clientCert === null && $caCert === null) {
            return null;
        }

        return new self($insecureSkipVerify, $minVersion, $clientCert, $clientKey, $caCert);
    }

    /**
     * @throws ConfigException naming tls.<key> when a file path is not an existing file
     */
    private static function resolved(string $key, #[\SensitiveParameter] ?string $value): ?string
    {
        if ($value === null || str_contains($value, self::PEM_BEGIN)) {
            return $value;
        }
        // realpath() throws on a NUL byte, with the value in its trace.
        $resolved = str_contains($value, "\0") ? false : realpath($value);
        if ($resolved === false || ! is_file($resolved)) {
            throw new ConfigException(sprintf(
                'tls.%s file not found; a relative path is resolved against the current directory, and inline PEM needs its -----BEGIN line',
                $key
            ));
        }

        return $resolved;
    }

    /**
     * @return array{insecure_skip_verify?: true, min_version?: string, client_cert?: string, client_key?: string, ca_cert?: string}
     */
    private function build(#[\SensitiveParameter] ?string $clientCert, #[\SensitiveParameter] ?string $clientKey, ?string $caCert): array
    {
        $array = [];
        if ($this->insecureSkipVerify) {
            $array['insecure_skip_verify'] = true;
        }

        return $array + array_filter(
            ['min_version' => $this->minVersion, 'client_cert' => $clientCert, 'client_key' => $clientKey, 'ca_cert' => $caCert],
            static fn (?string $value): bool => $value !== null
        );
    }
}
