<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use function is_array;
use function is_object;
use function is_string;

/**
 * @internal
 * @psalm-import-type OperationIdSet from Types
 * @psalm-import-type RecordPaths from Types
 * @psalm-import-type SchemaTypeMap from Types
 */
final class ValidationState
{
    /** @var list<string> */
    public array $violations = [];

    /** @var list<string> */
    public array $diagnostics = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @var RecordPaths */
    private array $seenIds = [];

    /** @var OperationIdSet */
    private array $recordIds = [];

    /** @var SchemaTypeMap */
    public readonly array $types;

    public function __construct(
        object $document,
        public readonly string $schemaDir,
        public readonly SchemaResolver $resolver,
    ) {
        $this->types = $resolver->extractTypesMap($document);
    }

    /**
     * An orphan can name a record later in the document or in a nested scope.
     *
     * @param array<array-key, mixed> $records
     */
    public function collectRecordIds(array $records): void
    {
        foreach ($records as $record) {
            if (! is_object($record) || isset($record->openId)) {
                continue;
            }

            if (isset($record->id) && is_string($record->id)) {
                $this->recordIds[$record->id] = true;
            }

            if (isset($record->log) && is_array($record->log)) {
                $this->collectRecordIds($record->log);
            }
        }
    }

    public function checkOrphan(object $orphan, string $path): void
    {
        /** @var mixed $openId */
        $openId = $orphan->openId ?? null;
        if (is_string($openId) && isset($this->recordIds[$openId])) {
            $this->violations[] = "orphan close {$path}: openId '{$openId}' names a record in this document: double close";
        }
    }

    public function checkId(object $entry, string $kind, string $path): void
    {
        if (! isset($entry->id) || ! is_string($entry->id)) {
            return;
        }

        $id = $entry->id;
        if (isset($this->seenIds[$id])) {
            $this->violations[] = "{$kind} {$path}: duplicate id '{$id}' (already used at {$this->seenIds[$id]})";

            return;
        }

        $this->seenIds[$id] = $path;
    }
}
