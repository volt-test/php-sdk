<?php

namespace VoltTest;

/**
 * A body_json, or a check number other than a plain integer, read by VoltTest::fromJson(), held
 * as its JSON text with white space outside strings removed, so number literals such as 19.90, {}
 * and string escapes are written back as read.
 *
 * @internal
 */
final readonly class RawJson implements \JsonSerializable
{
    public function __construct(public string $json)
    {
    }

    /**
     * Inside DefinitionJson::encode() a placeholder that is swapped for the text; elsewhere, such as
     * a user's own json_encode(), the decoded value, whose numbers PHP may write differently.
     */
    public function jsonSerialize(): mixed
    {
        return DefinitionJson::placeholder($this->json)
            ?? json_decode($this->json, false, 512, JSON_THROW_ON_ERROR);
    }
}
