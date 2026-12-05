<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree\Exception;

/**
 * Message format: the depth
 *
 * @internal
 */
final class NegativeMaxDepth extends RuntimeException
{
    public function __construct(public readonly int $maxDepth)
    {
        parent::__construct((string) $maxDepth);
    }
}
