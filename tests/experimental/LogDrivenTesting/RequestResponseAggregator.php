<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Experimental\LogDrivenTesting;

use Koriym\SemanticLogger\CloseEntry;
use Koriym\SemanticLogger\LogJson;
use Koriym\SemanticLogger\OpenEntry;
use Koriym\SemanticLogger\Types;

use function str_ends_with;
use function strlen;
use function substr;

/**
 * Aggregates the recorded opens and closes into flat request/response pairs
 *
 * @psalm-import-type PublicRecord from Types
 */
final class RequestResponseAggregator
{
    /**
     * Extract request/response pairs from LogJson
     *
     * @return RequestResponsePair[]
     */
    public function aggregate(LogJson $logJson): array
    {
        $opens = [];
        $closes = [];
        $this->collect($logJson->toArray()['log'], $opens, $closes);

        $pairs = [];
        foreach ($opens as $open) {
            foreach ($closes as $close) {
                if ($this->isMatchingPair($open, $close)) {
                    $pairs[] = new RequestResponsePair($open, $close);
                    break;
                }
            }
        }

        return $pairs;
    }

    /**
     * Opens in the order they were opened, closes in the order their intervals ended.
     *
     * @param list<PublicRecord> $records
     * @param list<OpenEntry>    $opens
     * @param list<CloseEntry>   $closes
     *
     * @param-out list<OpenEntry>  $opens
     * @param-out list<CloseEntry> $closes
     */
    private function collect(array $records, array &$opens, array &$closes): void
    {
        foreach ($records as $record) {
            if (isset($record['openId'])) {
                $closes[] = new CloseEntry($record['id'], $record['type'], $record['schemaUrl'], $record['context'], $record['openId']);

                continue;
            }

            if (! isset($record['close']) && ! isset($record['log'])) {
                continue;
            }

            $opens[] = new OpenEntry($record['id'], $record['type'], $record['schemaUrl'], $record['context']);
            /** @var list<PublicRecord> $children */
            $children = $record['log'] ?? [];
            $this->collect($children, $opens, $closes);
            if (! isset($record['close'])) {
                continue;
            }

            $close = $record['close'];
            $closes[] = new CloseEntry($close['id'], $close['type'], $close['schemaUrl'], $close['context'], $record['id']);
        }
    }

    /**
     * Check if open and close operations form a logical pair
     */
    private function isMatchingPair(OpenEntry $open, CloseEntry $close): bool
    {
        // For semantic logging, we need to determine if operations are related
        // This is a simple heuristic based on type similarity

        // Extract base type from request type (e.g., "validation" from "validation")
        $openBaseType = $this->extractBaseType($open->type);
        $closeBaseType = $this->extractBaseType($close->type);

        return $openBaseType === $closeBaseType;
    }

    /**
     * Extract base type from operation type
     */
    private function extractBaseType(string $type): string
    {
        // Remove common suffixes like "_start", "_complete", "_result"
        $suffixes = ['_start', '_complete', '_result', '_success', '_failure'];

        foreach ($suffixes as $suffix) {
            if (str_ends_with($type, $suffix)) {
                return substr($type, 0, -strlen($suffix));
            }
        }

        return $type;
    }
}
