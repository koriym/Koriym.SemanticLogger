<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use InvalidArgumentException;
use JsonSchema\Validator;
use RuntimeException;

use function array_push;
use function basename;
use function dirname;
use function file_exists;
use function file_get_contents;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function json_decode;
use function property_exists;

final class SemanticLogValidator
{
    private readonly ContextMetadataChecker $metadataChecker;
    private readonly CoreDiagnostic $coreDiagnostic;

    public function __construct()
    {
        $this->metadataChecker = new ContextMetadataChecker();
        $this->coreDiagnostic = new CoreDiagnostic();
    }

    /**
     * @throws InvalidArgumentException When the log file or schema directory cannot be read, or the log is not a JSON object.
     * @throws RuntimeException When the envelope schema bundled with this package is missing.
     */
    public function validate(string $logFile, string $schemaDir): ValidationResult
    {
        if (! file_exists($logFile)) {
            throw new InvalidArgumentException("Log file not found: {$logFile}");
        }

        if (! file_exists($schemaDir)) {
            throw new InvalidArgumentException("Schema directory not found: {$schemaDir}");
        }

        $contents = file_get_contents($logFile);
        if ($contents === false) {
            throw new InvalidArgumentException("Cannot read log file: {$logFile}");
        }

        $logData = json_decode($contents);
        if ($logData === null) {
            throw new InvalidArgumentException("Invalid JSON in log file: {$logFile}");
        }

        if (! is_object($logData)) {
            throw new InvalidArgumentException('Log data must be an object');
        }

        $state = new ValidationState($logData, $schemaDir, new SchemaResolver());
        $this->validateRootSchema($logData, $state);
        if (isset($logData->log) && is_array($logData->log)) {
            $state->collectRecordIds($logData->log);
            $this->validateRecords($logData->log, $state);
        }

        return new ValidationResult($state->violations, $state->diagnostics, $state->warnings);
    }

    /** @param array<array-key, mixed> $records */
    private function validateRecords(array $records, ValidationState $state, string|null $parentPath = null): void
    {
        foreach ($records as $index => $record) {
            if (! is_object($record)) {
                continue;
            }

            $path = $parentPath === null ? "log[{$index}]" : "{$parentPath}.log[{$index}]";
            if ($parentPath === null && isset($record->openId)) {
                $this->validateEntry($record, 'orphan close', $path, $state);
                $state->checkOrphan($record, $path);

                continue;
            }

            $this->validateRecord($record, $path, $state);
        }
    }

    private function validateRecord(object $record, string $path, ValidationState $state): void
    {
        $this->validateEntry($record, $this->recordKind($record), $path, $state);

        $hasLog = isset($record->log) && is_array($record->log);
        $hasClose = isset($record->close) && is_object($record->close);

        if ($hasLog && ! $hasClose) {
            $state->warnings[] = "interval {$path}: unclosed (log present without a matching close)";
        }

        if (($record->type ?? null) === CoreSchema::TRUNCATED_TYPE) {
            $state->warnings[] = $this->truncationWarning($record, $path);
        }

        if ($hasLog) {
            /** @var array<array-key, mixed> $nested */
            $nested = $record->log;
            $this->validateRecords($nested, $state, $path);
        }

        if (! $hasClose) {
            return;
        }

        /** @var object $close */
        $close = $record->close;
        $this->validateEntry($close, 'close', "{$path}.close", $state);
    }

    /** A record is an interval when it carries `close` or `log` (even empty); otherwise it is a point. */
    private function recordKind(object $record): string
    {
        if (isset($record->close) || (isset($record->log) && is_array($record->log))) {
            return 'interval';
        }

        return 'point';
    }

    private function validateEntry(object $contextData, string $kind, string $path, ValidationState $state): void
    {
        $state->checkId($contextData, $kind, $path);
        if (! isset($contextData->context, $contextData->type)) {
            return;
        }

        /** @var mixed $type */
        $type = $contextData->type;
        if (is_string($type) && $this->coreDiagnostic->isDiagnosticType($type)) {
            $state->diagnostics[] = $this->coreDiagnostic->describe($contextData, $path, $type);
            $this->validateCoreDiagnostic($contextData, $type, $kind, $path, $state);

            return;
        }

        // Truncation uses a bundled schema but is a warning, not a diagnostic.
        if ($type === CoreSchema::TRUNCATED_TYPE) {
            $this->validateCoreDiagnostic($contextData, $type, $kind, $path, $state);

            return;
        }

        if (! is_string($type)) {
            array_push($state->violations, ...$this->metadataChecker->check($contextData, $path));

            return;
        }

        $schemaUrl = $state->resolver->resolveSchemaUrl($contextData, $type, $state->types, $kind, $path, $state->violations);
        if ($schemaUrl === null) {
            return;
        }

        $metadataViolations = $this->metadataChecker->check($state->resolver->withResolvedSchemaUrl($contextData, $schemaUrl), $path);
        if ($metadataViolations !== []) {
            array_push($state->violations, ...$metadataViolations);

            return;
        }

        $this->validateSingleContext($contextData, $schemaUrl, $kind, $path, $state);
    }

    private function validateCoreDiagnostic(object $entry, string $type, string $kind, string $path, ValidationState $state): void
    {
        $canonicalUrl = $this->coreDiagnostic->schemaUrlFor($type);
        $schemaUrl = $state->resolver->resolveSchemaUrl($entry, $type, $state->types, $kind, $path, $state->violations);
        if ($schemaUrl === null) {
            return;
        }

        if ($canonicalUrl === null || $schemaUrl !== $canonicalUrl) {
            $state->violations[] = "{$kind} {$path}: core diagnostic '{$type}' must use the canonical schema URL: {$canonicalUrl}";

            return;
        }

        $filename = basename($canonicalUrl);
        $schemaFile = dirname(__DIR__) . '/docs/schemas/' . $filename;
        // @codeCoverageIgnoreStart
        if (! file_exists($schemaFile)) {
            $state->violations[] = "{$kind} {$path}: bundled core schema not found: {$filename}";

            return;
        }

        // @codeCoverageIgnoreEnd

        $schema = $state->resolver->loadSchema($schemaFile, $kind, $path, $state->violations);
        if ($schema === null) {
            return; // @codeCoverageIgnore
        }

        $context = $entry->context ?? null;
        if (! is_object($context)) {
            $state->violations[] = "{$kind} {$path}: invalid context structure";

            return;
        }

        $this->performValidation($context, $schema, "{$kind} {$path}.context ({$type})", $state);
    }

    private function validateSingleContext(object $contextData, string $schemaUrl, string $kind, string $path, ValidationState $state): void
    {
        $type = $contextData->type ?? null;
        $context = $contextData->context ?? null;

        if (! is_string($type) || ! is_object($context)) {
            $state->violations[] = "{$kind} {$path}: invalid context structure";

            return;
        }

        $schemaFile = $state->resolver->resolveSchemaPath($schemaUrl, $state->schemaDir);
        if ($schemaFile === null) {
            $state->violations[] = "{$kind} {$path}: schema file not found: {$schemaUrl}";

            return;
        }

        $schema = $state->resolver->loadSchema($schemaFile, $kind, $path, $state->violations);
        if ($schema === null) {
            return;
        }

        $this->performValidation($context, $schema, "{$kind} {$path}.context ({$type})", $state);
    }

    private function validateRootSchema(object $logData, ValidationState $state): void
    {
        $schemaFile = dirname(__DIR__) . '/docs/schemas/semantic-log.json';
        if (! file_exists($schemaFile)) {
            throw new RuntimeException("Bundled semantic-log schema not found: {$schemaFile}"); // @codeCoverageIgnore
        }

        $schema = $state->resolver->loadSchema($schemaFile, 'root', 'root', $state->violations);
        if ($schema === null) {
            return; // @codeCoverageIgnore
        }

        $this->performValidation($logData, $schema, 'root', $state);
    }

    private function performValidation(object $context, object $schema, string $location, ValidationState $state): void
    {
        $validator = new Validator();
        $validator->validate($context, $schema);
        if ($validator->isValid()) {
            return;
        }

        foreach ($validator->getErrors() as $error) {
            if (! is_array($error)) {
                continue; // @codeCoverageIgnore
            }

            $property = isset($error['property']) && is_string($error['property']) ? $error['property'] : '';
            $message = isset($error['message']) && is_string($error['message']) ? $error['message'] : 'Validation failed';
            $state->violations[] = "{$location}: {$message} at '{$property}'";
        }
    }

    private function truncationWarning(object $record, string $path): string
    {
        /** @var mixed $context */
        $context = $record->context ?? null;
        $dropped = $this->intOrUnknown($context, 'dropped');
        $limit = $this->intOrUnknown($context, 'limit');

        return "point {$path}: log truncated ({$dropped} records not recorded after the {$limit}-record limit)";
    }

    private function intOrUnknown(mixed $context, string $name): string
    {
        if (! is_object($context) || ! property_exists($context, $name)) {
            return '?';
        }

        /** @var mixed $value */
        $value = $context->{$name};

        return is_int($value) ? (string) $value : '?';
    }
}
