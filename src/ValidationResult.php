<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

/** What SemanticLogValidator found in one log document. */
final class ValidationResult
{
    /**
     * @param list<string> $violations  Schema and structural errors.
     * @param list<string> $diagnostics Entries the logger itself recorded (`semantic_logger_error`, `semantic_logger_invalid_context`).
     * @param list<string> $warnings    Findings that never fail validation: unclosed intervals, a truncated log.
     */
    public function __construct(
        public readonly array $violations,
        public readonly array $diagnostics,
        public readonly array $warnings,
    ) {
    }

    public function isValid(): bool
    {
        return $this->violations === [];
    }
}
