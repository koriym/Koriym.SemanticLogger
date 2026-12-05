<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

interface TopLevelAwareInterface
{
    /** True when no operation is open, including opens past the record limit. */
    public function isTopLevel(): bool;
}
