<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use JsonSerializable;
use Override;
use SplStack;

use function array_map;
use function array_reverse;
use function iterator_to_array;

/**
 * Semantic operation logger with a single behavior: totality.
 *
 * This logger never throws. Recording failures (a context that cannot be
 * serialized) and protocol misuse (closing without an open, LIFO violations,
 * unclosed operations at flush) are recorded as core-owned diagnostic entries
 * instead of exceptions — a logging failure can never break the application,
 * and "nothing happened" never has to be inferred from absence.
 *
 * A session records at most `$maxRecords` opens, events and rejected-close
 * diagnostics. Beyond that it stops recording rather than growing without
 * bound — opens past the limit are only counted, so even unbounded nesting
 * keeps memory flat — and the flush carries one `semantic_logger_truncated`
 * marker.
 *
 * @psalm-import-type DiagnosticData from Types
 * @psalm-import-type DiagnosticCode from Types
 * @psalm-import-type FrozenContext from Types
 * @psalm-import-type LogRecordList from Types
 * @psalm-import-type LogSessionArray from Types
 * @psalm-import-type SchemaLinks from Types
 * @psalm-import-type TruncationData from Types
 * @psalm-import-type TypeCounts from Types
 */
final class SemanticLogger implements SemanticLoggerInterface, TopLevelAwareInterface, JsonSerializable
{
    /** Ample for a request (tens of records), and small enough that the rendered tree still fits an agent's context. */
    public const DEFAULT_MAX_RECORDS = 1000;

    /** @var LogRecordList Opens, events and closes in record order. */
    private array $records = [];

    /** @var SplStack<OpenEntry> */
    private SplStack $openStack;

    /** @var TypeCounts */
    private array $typeCounts = [];
    private readonly ContextFreezer $contextFreezer;

    /** Opens, events and rejected-close diagnostics counted against the limit. */
    private int $limitedCount = 0;

    /** Opens past the limit that are still open: counted, never kept, so unbounded nesting stays O(1) memory. */
    private int $unrecordedDepth = 0;
    private int $dropped = 0;
    private string $firstDroppedType = '';

    /** Bumped at every reset: ids restart per session, so an id alone cannot tell a flushed open from its replacement. */
    private int $sessionGeneration = 0;

    /** @param positive-int $maxRecords */
    public function __construct(
        private readonly int $maxRecords = self::DEFAULT_MAX_RECORDS,
    ) {
        /** @var SplStack<OpenEntry> $openStack */
        $openStack = new SplStack();
        $this->openStack = $openStack;
        $this->contextFreezer = new ContextFreezer();
    }

    #[Override]
    public function open(AbstractContext $context): string
    {
        if ($this->isFull()) {
            return $this->dropOpen($context);
        }

        // Freezing runs the context's jsonSerialize(), which may reenter this
        // logger, so every state read comes after it.
        $frozen = $this->freeze($context, 'open');
        if ($this->isFull()) {
            return $this->dropOpen($context);
        }

        $operationId = $this->nextId($frozen['type']);
        $open = new OpenEntry(
            $operationId,
            $frozen['type'],
            $frozen['schemaUrl'],
            $frozen['context'],
            $this->currentOpenId(),
        );
        $this->openStack->push($open);

        $this->limitedCount++;
        $this->records[] = $open;
        if ($frozen['diagnostic'] !== null) {
            $frozen['diagnostic']['relatedId'] = $operationId;
            $this->recordDiagnostic($frozen['diagnostic'], $operationId);
        }

        return $operationId;
    }

    #[Override]
    public function event(AbstractContext $context): void
    {
        if ($this->isFull()) {
            $this->dropEvent($context);

            return;
        }

        $frozen = $this->freeze($context, 'event');
        if ($this->isFull()) {
            $this->dropEvent($context);

            return;
        }

        $this->limitedCount++;
        $eventId = $this->nextId($frozen['type']);
        $currentOpenId = $this->currentOpenId();
        $this->records[] = new EventEntry(
            $eventId,
            $frozen['type'],
            $frozen['schemaUrl'],
            $frozen['context'],
            $currentOpenId,
        );
        if ($frozen['diagnostic'] !== null) {
            $frozen['diagnostic']['relatedId'] = $eventId;
            $this->recordDiagnostic($frozen['diagnostic'], $currentOpenId);
        }
    }

    #[Override]
    public function close(AbstractContext $context, string $openId): void
    {
        if ($this->dropsClose($openId)) {
            $this->dropClose($context, $openId);

            return;
        }

        // Freezing runs the context's jsonSerialize(), which may reenter this
        // logger (flush, open, close): the close is judged against the state
        // found after it, and nothing below runs user code.
        $generation = $this->sessionGeneration;
        $frozen = $this->freeze($context, 'close');
        if ($this->sessionGeneration !== $generation) {
            $this->rejectStaleClose($frozen, $openId);

            return;
        }

        if ($this->dropsClose($openId)) {
            $this->dropClose($context, $openId);

            return;
        }

        $lastOpenId = $this->currentOpenId();
        if ($lastOpenId === null) {
            $this->recordRejectedClose('close_without_open', 'Cannot close operation: no open operations', $frozen, $openId, null);

            return;
        }

        if ($lastOpenId !== $openId) {
            $this->recordRejectedClose(
                'close_id_mismatch',
                "Cannot close operation '{$openId}': expected '{$lastOpenId}' (LIFO order required)",
                $frozen,
                $openId,
                $lastOpenId,
            );

            return;
        }

        $this->openStack->pop();

        // A recorded open always gets its close, even past the limit, so no
        // recorded interval reads as interrupted.
        $closeId = $this->nextId($frozen['type']);
        // A close-time diagnostic belongs inside the scope the close ends.
        if ($frozen['diagnostic'] !== null) {
            $frozen['diagnostic']['relatedId'] = $openId;
            $this->recordDiagnostic($frozen['diagnostic'], $openId);
        }

        $this->records[] = new CloseEntry(
            $closeId,
            $frozen['type'],
            $frozen['schemaUrl'],
            $frozen['context'],
            $openId,
        );
    }

    #[Override]
    public function isTopLevel(): bool
    {
        return $this->openStack->isEmpty() && $this->unrecordedDepth === 0;
    }

    #[Override]
    public function jsonSerialize(): mixed
    {
        return $this->snapshot()->jsonSerialize();
    }

    /** @return LogSessionArray */
    public function toArray(): array
    {
        return $this->snapshot()->toArray();
    }

    /** @param SchemaLinks $links */
    #[Override]
    public function flush(array $links = []): LogJson
    {
        try {
            if ($this->hasUnclosed()) {
                $this->recordDiagnostic($this->unclosedDiagnostic(), null);
            }

            if ($this->dropped > 0) {
                $this->records[] = $this->truncationEntry($this->nextId(CoreSchema::TRUNCATED_TYPE));
            }

            return new LogJson(CoreSchema::LOG_URL, $this->records, $links);
        } finally {
            $this->resetState();
        }
    }

    /** Non-destructive view of the session; previews the entries flush() would add. */
    private function snapshot(): LogJson
    {
        $records = $this->records;
        if ($this->hasUnclosed()) {
            $records[] = $this->diagnosticEntry(
                $this->unclosedDiagnostic(),
                null,
                $this->previewId(CoreSchema::DIAGNOSTIC_TYPE),
            );
        }

        if ($this->dropped > 0) {
            $records[] = $this->truncationEntry($this->previewId(CoreSchema::TRUNCATED_TYPE));
        }

        return new LogJson(CoreSchema::LOG_URL, $records);
    }

    private function resetState(): void
    {
        /** @var SplStack<OpenEntry> $openStack */
        $openStack = new SplStack();
        $this->openStack = $openStack;
        $this->records = [];
        $this->typeCounts = [];
        $this->limitedCount = 0;
        $this->unrecordedDepth = 0;
        $this->dropped = 0;
        $this->firstDroppedType = '';
        $this->sessionGeneration++;
    }

    /**
     * @param 'open'|'event'|'close' $kind
     *
     * @return FrozenContext
     *
     * @phpstan-impure Runs the context's jsonSerialize(), which may reenter this logger.
     */
    private function freeze(AbstractContext $context, string $kind): array
    {
        return $this->contextFreezer->freeze($context, $kind);
    }

    private function isFull(): bool
    {
        return $this->limitedCount >= $this->maxRecords;
    }

    /**
     * Only recorded opens count: an open past the limit has no id in the log to
     * name, and the truncation marker already says recording stopped.
     */
    private function hasUnclosed(): bool
    {
        return ! $this->openStack->isEmpty();
    }

    /**
     * A close that leaves no record: it ends an open past the limit, or it is
     * a rejected close the full log has no room to report.
     */
    private function dropsClose(string $openId): bool
    {
        if ($this->unrecordedDepth > 0) {
            return true;
        }

        return $this->isFull() && $this->currentOpenId() !== $openId;
    }

    /**
     * Unrecorded opens always sit above every recorded one, so while any is
     * open a close naming a recorded open skips over them (a LIFO violation)
     * and any other close ends the innermost unrecorded open.
     */
    private function dropClose(AbstractContext $context, string $openId): void
    {
        if ($this->unrecordedDepth === 0 || $this->isRecordedOpen($openId)) {
            $this->drop(CoreSchema::DIAGNOSTIC_TYPE);

            return;
        }

        $this->unrecordedDepth--;
        $this->drop($this->contextFreezer->typeOf($context));
    }

    private function isRecordedOpen(string $openId): bool
    {
        foreach ($this->openStack as $open) {
            if ($open->id === $openId) {
                return true;
            }
        }

        return false;
    }

    /** @return string An id for the caller to pass to close(); it names no record. */
    private function dropOpen(AbstractContext $context): string
    {
        $type = $this->contextFreezer->typeOf($context);
        $this->unrecordedDepth++;
        $this->drop($type);

        return $this->nextId($type);
    }

    private function dropEvent(AbstractContext $context): void
    {
        $this->drop($this->contextFreezer->typeOf($context));
    }

    private function drop(string $type): void
    {
        if ($this->dropped === 0) {
            $this->firstDroppedType = $type;
        }

        $this->dropped++;
    }

    private function truncationEntry(string $id): EventEntry
    {
        /** @var TruncationData $context */
        $context = [
            'limit' => $this->maxRecords,
            'dropped' => $this->dropped,
            'firstDroppedType' => $this->firstDroppedType,
        ];

        return new EventEntry($id, CoreSchema::TRUNCATED_TYPE, CoreSchema::TRUNCATED_URL, $context);
    }

    private function currentOpenId(): string|null
    {
        return $this->openStack->isEmpty() ? null : $this->openStack->top()->id;
    }

    private function nextId(string $type): string
    {
        $this->typeCounts[$type] = ($this->typeCounts[$type] ?? 0) + 1;

        return $type . '_' . $this->typeCounts[$type];
    }

    private function previewId(string $type): string
    {
        return $type . '_' . (($this->typeCounts[$type] ?? 0) + 1);
    }

    /** @param DiagnosticData $diagnostic */
    private function recordDiagnostic(array $diagnostic, string|null $openId): void
    {
        $this->records[] = $this->diagnosticEntry($diagnostic, $openId);
    }

    /** @param DiagnosticData $diagnostic */
    private function diagnosticEntry(array $diagnostic, string|null $openId, string|null $id = null): EventEntry
    {
        return new EventEntry(
            $id ?? $this->nextId(CoreSchema::DIAGNOSTIC_TYPE),
            CoreSchema::DIAGNOSTIC_TYPE,
            CoreSchema::DIAGNOSTIC_URL,
            $diagnostic,
            $openId,
        );
    }

    /**
     * @param DiagnosticCode $code
     * @param FrozenContext  $frozen
     */
    private function recordRejectedClose(
        string $code,
        string $message,
        array $frozen,
        string $attemptedId,
        string|null $currentOpenId,
    ): void {
        $this->limitedCount++;
        $diagnostic = [
            'code' => $code,
            'message' => $message,
            'relatedId' => $attemptedId,
        ];

        if ($frozen['diagnostic'] === null) {
            $diagnostic['discardedContext'] = $frozen['context'];
        }

        if (isset($frozen['diagnostic']['exceptionClass'])) {
            $diagnostic['exceptionClass'] = $frozen['diagnostic']['exceptionClass'];
        }

        $this->recordDiagnostic($diagnostic, $currentOpenId);
    }

    /**
     * The open this close names was flushed away while the close context was
     * being serialized; whatever is open now belongs to another session.
     *
     * @param FrozenContext $frozen
     */
    private function rejectStaleClose(array $frozen, string $openId): void
    {
        if ($this->isFull()) {
            $this->drop(CoreSchema::DIAGNOSTIC_TYPE);

            return;
        }

        $this->recordRejectedClose(
            'close_without_open',
            "Cannot close operation '{$openId}': its session was flushed",
            $frozen,
            $openId,
            null,
        );
    }

    /** @return DiagnosticData */
    private function unclosedDiagnostic(): array
    {
        return [
            'code' => 'unclosed_at_flush',
            'message' => 'Log session ended with unclosed operations.',
            'unclosedIds' => array_map(
                static fn (OpenEntry $entry): string => $entry->id,
                array_reverse(iterator_to_array($this->openStack, false)),
            ),
        ];
    }
}
