<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use PHPUnit\Framework\TestCase;

final class CoreDiagnosticTest extends TestCase
{
    /** @dataProvider provideEntries */
    public function testDescribe(object $entry, string $expected): void
    {
        $this->assertSame($expected, (new CoreDiagnostic())->describe($entry, 'log[0]', 'semantic_logger_error'));
    }

    /** @return array<string, array{object, string}> */
    public static function provideEntries(): array
    {
        return [
            'code and message' => [
                (object) ['context' => (object) ['code' => 'close_without_open', 'message' => 'No open']],
                '[log[0]] semantic_logger_error (close_without_open): No open',
            ],
            'code and message in errors[0]' => [
                (object) ['context' => (object) ['errors' => [(object) ['code' => 'serialization_failed', 'message' => 'Inf']]]],
                '[log[0]] semantic_logger_error (serialization_failed): Inf',
            ],
            'code only' => [
                (object) ['context' => (object) ['code' => 'close_without_open']],
                '[log[0]] semantic_logger_error (close_without_open)',
            ],
            'no code' => [
                (object) ['context' => (object) ['message' => 'No open']],
                '[log[0]] semantic_logger_error',
            ],
            'errors[0] is not an object' => [
                (object) ['context' => (object) ['errors' => ['broken'], 'code' => 'close_without_open']],
                '[log[0]] semantic_logger_error (close_without_open)',
            ],
            'context is not an object' => [
                (object) ['context' => 'broken'],
                '[log[0]] semantic_logger_error',
            ],
            'no context' => [
                (object) [],
                '[log[0]] semantic_logger_error',
            ],
        ];
    }
}
