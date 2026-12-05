<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

/**
 * An event, as recorded. `openId` is the scope it was recorded in.
 *
 * @psalm-import-type ContextData from Types
 * @internal
 */
final class EventEntry
{
    /** @param ContextData $context */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $schemaUrl,
        public readonly array $context,
        public readonly string|null $openId = null,
    ) {
    }
}
