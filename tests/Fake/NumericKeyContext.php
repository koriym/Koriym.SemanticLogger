<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use JsonSerializable;

/** A context whose top-level and nested keys are all numeric strings. */
final class NumericKeyContext extends AbstractContext implements JsonSerializable
{
    public const TYPE = 'numeric_key_context';
    public const SCHEMA_URL = 'https://example.com/schemas/numeric-key.json';

    public function jsonSerialize(): mixed
    {
        return (object) ['0' => 'a', '1' => 'b', 'nested' => (object) ['0' => 'x'], 'deep' => ['k' => ['v' => 1]]];
    }
}
