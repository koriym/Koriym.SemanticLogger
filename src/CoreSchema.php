<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

/** @internal */
final class CoreSchema
{
    public const LOG_URL = 'https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json';
    public const DIAGNOSTIC_TYPE = 'semantic_logger_error';
    public const DIAGNOSTIC_URL = 'https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-error.json';
    public const INVALID_CONTEXT_TYPE = 'semantic_logger_invalid_context';
    public const INVALID_CONTEXT_URL = 'https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-invalid-context.json';
    public const TRUNCATED_TYPE = 'semantic_logger_truncated';
    public const TRUNCATED_URL = 'https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-truncated.json';
}
