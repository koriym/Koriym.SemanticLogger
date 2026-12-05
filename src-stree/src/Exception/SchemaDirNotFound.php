<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree\Exception;

/**
 * Message format: the schema directory
 *
 * @internal
 */
final class SchemaDirNotFound extends RuntimeException
{
    public function __construct(public readonly string $schemaDir)
    {
        parent::__construct($schemaDir);
    }
}
