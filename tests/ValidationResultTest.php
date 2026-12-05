<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use PHPUnit\Framework\TestCase;

final class ValidationResultTest extends TestCase
{
    public function testViolationsAlwaysInvalidate(): void
    {
        $result = new ValidationResult(['bad'], [], []);

        $this->assertFalse($result->isValid());
    }

    public function testDiagnosticsDoNotInvalidate(): void
    {
        $result = new ValidationResult([], ['logger error'], []);

        $this->assertTrue($result->isValid());
    }

    public function testWarningsDoNotInvalidate(): void
    {
        $result = new ValidationResult([], [], ['interrupted']);

        $this->assertTrue($result->isValid());
    }
}
