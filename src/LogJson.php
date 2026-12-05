<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use JsonSerializable;
use Override;

use function array_is_list;
use function array_map;
use function is_array;

/**
 * @psalm-import-type LogRecordList from Types
 * @psalm-import-type OperationProfilesById from Types
 * @psalm-import-type LogSessionArray from Types
 * @psalm-import-type SchemaLinks from Types
 */
final class LogJson implements JsonSerializable
{
    /**
     * @param LogRecordList $records Opens, events and closes in record order.
     * @param SchemaLinks   $links
     *
     * @internal Obtain a LogJson from a logger's flush(), or from empty().
     */
    public function __construct(
        public readonly string $schemaUrl,
        private readonly array $records,
        public readonly array $links = [],
    ) {
    }

    /**
     * A log with no records, for SemanticLoggerInterface implementations that record nothing.
     *
     * @param SchemaLinks $links
     */
    public static function empty(array $links = []): self
    {
        return new self(CoreSchema::LOG_URL, [], $links);
    }

    public function isEmpty(): bool
    {
        return $this->records === [];
    }

    /**
     * The same log with each profile attached to the close of the open it is keyed by.
     *
     * @param OperationProfilesById $profiles
     *
     * @internal
     */
    public function withProfiles(array $profiles): self
    {
        $records = [];
        foreach ($this->records as $record) {
            $profile = $record instanceof CloseEntry ? $profiles[$record->openId] ?? null : null;
            $records[] = $record instanceof CloseEntry && $profile !== null ? $record->withProfile($profile) : $record;
        }

        return new self($this->schemaUrl, $records, $this->links);
    }

    /**
     * The JSON document. Same as toArray(), except that a context (and a
     * diagnostic's `discardedContext`) that json_encode() would write as a
     * list, which the envelope schema rejects, is a stdClass: an empty one, or
     * one keyed 0..n-1. Every other context stays an array.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function jsonSerialize(): array
    {
        $document = $this->toArray();
        $document['log'] = array_map($this->objectContexts(...), $document['log']);

        return $document;
    }

    /**
     * Render this log with the given renderer (double dispatch).
     *
     * The log does not know any concrete output format. It hands itself back to
     * the renderer, which decides how to present it (tree, markdown, ...), so
     * output formats can be swapped without touching the log.
     */
    public function render(LogRendererInterface $renderer): string
    {
        return $renderer->render($this);
    }

    /** @return LogSessionArray */
    public function toArray(): array
    {
        $log = (new LogTreeBuilder())->build($this->records);
        $result = [
            '$schema' => $this->schemaUrl,
            'log' => $log,
        ];

        if ($this->links !== []) {
            $result['links'] = $this->links;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $record
     *
     * @return array<array-key, mixed>
     */
    private function objectContexts(array $record): array
    {
        if (isset($record['context']) && is_array($record['context'])) {
            $context = $record['context'];
            if (($record['type'] ?? null) === CoreSchema::DIAGNOSTIC_TYPE && isset($context['discardedContext']) && is_array($context['discardedContext'])) {
                $context['discardedContext'] = $this->objectIfList($context['discardedContext']);
            }

            $record['context'] = $this->objectIfList($context);
        }

        if (isset($record['close']) && is_array($record['close'])) {
            $record['close'] = $this->objectContexts($record['close']);
        }

        if (isset($record['log']) && is_array($record['log'])) {
            $record['log'] = array_map(
                fn (mixed $child): mixed => is_array($child) ? $this->objectContexts($child) : $child,
                $record['log'],
            );
        }

        return $record;
    }

    /**
     * @param array<array-key, mixed> $context
     *
     * @return array<array-key, mixed>|object
     */
    private function objectIfList(array $context): array|object
    {
        return array_is_list($context) ? (object) $context : $context;
    }
}
