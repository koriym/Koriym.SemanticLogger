<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

/**
 * An open, as recorded. `parentId` is the open that was innermost at the time.
 *
 * @psalm-import-type ContextData from Types
 * @internal
 */
final class OpenEntry
{
    /** @param ContextData $context */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $schemaUrl,
        public readonly array $context,
        public readonly string|null $parentId = null,
    ) {
    }
}
