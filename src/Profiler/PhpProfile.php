<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Profiler;

use JsonSerializable;
use Override;

use function microtime;

/** @internal */
final class PhpProfile implements JsonSerializable
{
    public function __construct(
        public readonly float $wallTime = 0.0,
        private readonly float $startTime = 0.0,
    ) {
    }

    public static function start(): self
    {
        return new self(startTime: microtime(true));
    }

    public function stop(): self
    {
        return new self(wallTime: microtime(true) - $this->startTime);
    }

    /** @return array{wall_time: float} */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['wall_time' => $this->wallTime];
    }
}
