<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Profiler;

use PHPUnit\Framework\TestCase;

use function usleep;

class PhpProfileTest extends TestCase
{
    public function testStartHasNoWallTimeYet(): void
    {
        $this->assertSame(0.0, PhpProfile::start()->wallTime);
    }

    public function testStopMeasuresElapsedWallTime(): void
    {
        $started = PhpProfile::start();
        usleep(1000);

        $stopped = $started->stop();

        $this->assertNotSame($started, $stopped);
        $this->assertGreaterThan(0.0, $stopped->wallTime);
        $this->assertLessThan(1.0, $stopped->wallTime);
    }

    public function testJsonSerializeCarriesWallTime(): void
    {
        $this->assertSame(['wall_time' => 0.25], (new PhpProfile(0.25))->jsonSerialize());
    }
}
