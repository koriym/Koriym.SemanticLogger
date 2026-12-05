<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use Closure;
use JsonSerializable;

/** A context that calls back into its own logger while being serialized. */
final class ReenteringContext extends AbstractContext implements JsonSerializable
{
    public const TYPE = 'reentering_context';
    public const SCHEMA_URL = 'https://example.com/schemas/reentering.json';

    /** @param Closure(): void $reenter */
    public function __construct(
        private readonly Closure $reenter,
    ) {
    }

    public function jsonSerialize(): mixed
    {
        ($this->reenter)();

        return ['reentered' => true];
    }
}
