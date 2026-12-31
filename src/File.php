<?php

namespace VoltTest;

use VoltTest\Checks\Blank;
use VoltTest\Exceptions\ConfigException;

/**
 * One file of a Step::multipart() body: a file on disk, or bytes held in the test.
 */
final readonly class File
{
    // An RFC 7231 media type: type/subtype of token characters, then optional parameters.
    private const MEDIA_TYPE = '/\A[a-zA-Z0-9!#$%&\'*+.^_`|~-]+\/[a-zA-Z0-9!#$%&\'*+.^_`|~-]+\s*(;.*)?\z/s';

    private function __construct(
        private ?string $path,
        #[\SensitiveParameter]
        private ?string $contentBase64,
        private ?string $filename,
        private ?string $contentType,
    ) {
    }

    /**
     * A file read from disk by the engine when the run starts. In a scenario made with
     * VoltTest::scenario(), a relative path is read from the current directory of the PHP process and
     * written as given, so a stored cloud test holds no local folder. In a scenario class, and in a
     * SharedSteps class that any scenario includes, a relative path is read from the folder of the
     * class file; a cloud test then stores the path from the current directory to the file, so start
     * PHP in your project's folder. run() and cloud() throw when the file does not exist.
     * On VoltTest Cloud the file is uploaded with the test before the run starts.
     *
     * Example: File::path('fixtures/avatar.png', contentType: 'image/png')
     *
     * @param string|null $filename The name sent in the part's Content-Disposition, which may hold
     *                              ${...} references. Null sends the last element of the path.
     * @param string|null $contentType The part's media type, e.g. 'image/png'. Null sends
     *                                 'application/octet-stream'.
     *
     * @throws ConfigException when the path or the filename is blank, not valid UTF-8 or has a
     *                         line break or NUL, or the content type is not a media type
     */
    public static function path(string $path, ?string $filename = null, ?string $contentType = null): self
    {
        if (preg_match('//u', $path) !== 1) {
            throw new ConfigException('File::path() path must be valid UTF-8');
        }
        if (Blank::is($path)) {
            throw new ConfigException("File::path() path is blank; pass the file's path, such as 'fixtures/avatar.png'");
        }
        if (self::hasBreak($path)) {
            throw new ConfigException('File::path() path must not contain a line break (CR or LF) or NUL');
        }

        return new self($path, null, self::filename('File::path()', $filename), self::contentType('File::path()', $contentType));
    }

    /**
     * A file whose bytes are written into the test, as base64. The engine accepts at most 10 MiB
     * of such bytes in one test, binaryBody() included. VoltTest Cloud does not take them: cloud()
     * dispatch fails before anything is uploaded, so use File::path() there.
     *
     * Example: File::bytes(file_get_contents('avatar.png'), filename: 'avatar.png', contentType: 'image/png')
     *
     * @param string|null $filename The name sent in the part's Content-Disposition, which may hold
     *                              ${...} references. Null sends the form field name.
     * @param string|null $contentType The part's media type, e.g. 'image/png'. Null sends
     *                                 'application/octet-stream'.
     *
     * @throws ConfigException when $bytes is empty, the filename is blank, not valid UTF-8 or has
     *                         a line break or NUL, or the content type is not a media type
     */
    public static function bytes(#[\SensitiveParameter] string $bytes, ?string $filename = null, ?string $contentType = null): self
    {
        if ($bytes === '') {
            throw new ConfigException('File::bytes() needs at least one byte; to send an empty file, use File::path() with an empty file');
        }

        return new self(null, base64_encode($bytes), self::filename('File::bytes()', $filename), self::contentType('File::bytes()', $contentType));
    }

    /**
     * The path as given, or null for File::bytes().
     *
     * @internal
     */
    public function localPath(): ?string
    {
        return $this->path;
    }

    /**
     * The definition's FilePart keys.
     *
     * @internal
     *
     * @return array{path?: string, content_base64?: string, filename?: string, content_type?: string}
     */
    public function toArray(): array
    {
        $array = [];
        if ($this->path !== null) {
            $array['path'] = $this->path;
        }
        if ($this->contentBase64 !== null) {
            $array['content_base64'] = $this->contentBase64;
        }
        if ($this->filename !== null) {
            $array['filename'] = $this->filename;
        }
        if ($this->contentType !== null) {
            $array['content_type'] = $this->contentType;
        }

        return $array;
    }

    public function __debugInfo(): array
    {
        return ['path' => $this->path, 'filename' => $this->filename, 'contentType' => $this->contentType];
    }

    /**
     * @throws ConfigException when the filename is blank, not valid UTF-8 or has a line break or NUL
     */
    private static function filename(string $method, ?string $filename): ?string
    {
        if ($filename === null) {
            return null;
        }
        if (preg_match('//u', $filename) !== 1) {
            throw new ConfigException($method . ' filename must be valid UTF-8');
        }
        if (Blank::is($filename)) {
            throw new ConfigException($method . ' filename is blank; leave it out for the default');
        }
        if (self::hasBreak($filename)) {
            throw new ConfigException($method . ' filename must not contain a line break (CR or LF) or NUL');
        }

        return $filename;
    }

    /**
     * @throws ConfigException when the content type has a line break or NUL, or is not type/subtype
     */
    private static function contentType(string $method, ?string $contentType): ?string
    {
        if ($contentType === null) {
            return null;
        }
        if (self::hasBreak($contentType)) {
            throw new ConfigException($method . ' content type must not contain a line break (CR or LF) or NUL');
        }
        if (preg_match(self::MEDIA_TYPE, $contentType) !== 1) {
            throw new ConfigException($method . " content type must be a media type such as 'image/png', with a type and a subtype");
        }

        return $contentType;
    }

    private static function hasBreak(string $value): bool
    {
        return strpbrk($value, "\r\n\0") !== false;
    }
}
