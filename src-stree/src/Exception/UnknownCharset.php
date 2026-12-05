<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree\Exception;

/**
 * Message format: the charset
 *
 * @internal
 */
final class UnknownCharset extends RuntimeException
{
    public function __construct(public readonly string $charset)
    {
        parent::__construct($charset);
    }
}
