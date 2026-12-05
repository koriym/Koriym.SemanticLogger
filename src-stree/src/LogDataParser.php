<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree;

use Koriym\SemanticLogger\SchemaResolver;
use Koriym\SemanticLogger\Stree\Exception\RuntimeException;

use function array_combine;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function file_get_contents;
use function is_array;
use function is_file;
use function is_numeric;
use function is_readable;
use function is_scalar;
use function is_string;
use function json_decode;

/**
 * Builds the render trees from the public log shape, one per root record.
 *
 * @internal
 */
final class LogDataParser
{
    /** Stands in for a value its schema marks `"x-volatile": true`. */
    public const VOLATILE_MARK = '[volatile]';

    private int $orphanCloseSequence = 0;

    /** @var array<string, string> */
    private array $types = [];

    /** @var array<string, array<array-key, mixed>|null> */
    private array $schemas = [];

    /** @param string|null $schemaDir Where to look up context schemas whose `x-volatile` values are masked; null masks nothing */
    public function __construct(
        private readonly string|null $schemaDir = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $logData
     *
     * @return list<TreeNode> The root records, in recorded order
     */
    public function parseLogData(array $logData): array
    {
        $this->orphanCloseSequence = 0;
        $this->types = $this->typesOf($logData);

        if (! array_key_exists('log', $logData) || ! is_array($logData['log'])) {
            throw new RuntimeException('Invalid log data: missing log section');
        }

        $roots = [];
        foreach ($this->arrayItems($logData['log']) as $rootItem) {
            $roots[] = $this->isOrphan($rootItem) ? $this->createOrphanCloseNode($rootItem) : $this->parseEntry($rootItem);
        }

        return $roots;
    }

    /**
     * @param array<array-key, mixed> $items
     *
     * @return list<array<string, mixed>>
     */
    private function arrayItems(array $items): array
    {
        $result = [];
        /** @var mixed $item */
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $result[] = $this->normalizeMap($item);
        }

        return $result;
    }

    /** @param array<string, mixed> $entry */
    private function isInterval(array $entry): bool
    {
        return array_key_exists('close', $entry) || array_key_exists('log', $entry);
    }

    /** @param array<string, mixed> $entry */
    private function isOrphan(array $entry): bool
    {
        return array_key_exists('openId', $entry);
    }

    /** @param array<string, mixed> $entry */
    private function parseEntry(array $entry): TreeNode
    {
        return $this->isInterval($entry) ? $this->parseOpen($entry) : $this->parseEvent($entry);
    }

    /** @param array<string, mixed> $entry */
    private function parseOpen(array $entry): TreeNode
    {
        $context = $this->contextOf($entry);
        $children = [];
        if (array_key_exists('log', $entry) && is_array($entry['log'])) {
            foreach ($this->arrayItems($entry['log']) as $child) {
                $children[] = $this->parseEntry($child);
            }
        }

        $close = array_key_exists('close', $entry) && is_array($entry['close']) ? $this->normalizeMap($entry['close']) : null;

        return new TreeNode(
            $this->stringifyScalar($entry['id'] ?? null, 'unknown'),
            $this->stringifyScalar($entry['type'] ?? null, 'unknown'),
            $context,
            $this->extractExecutionTime($context),
            $children,
            $close === null ? null : $this->stringifyScalar($close['type'] ?? null, 'unknown'),
            $close === null ? [] : $this->contextOf($close),
            $close === null ? [] : $this->profileOf($close),
        );
    }

    /** @param array<string, mixed> $entry */
    private function parseEvent(array $entry): TreeNode
    {
        $context = $this->contextOf($entry);

        return new TreeNode(
            $this->stringifyScalar($entry['id'] ?? null, 'unknown'),
            $this->stringifyScalar($entry['type'] ?? null, 'unknown'),
            $context,
            $this->extractExecutionTime($context),
            isEvent: true,
        );
    }

    /** @param array<string, mixed> $closeEntry */
    private function createOrphanCloseNode(array $closeEntry): TreeNode
    {
        $context = $this->contextOf($closeEntry);

        return new TreeNode(
            $this->orphanCloseId($closeEntry['id'] ?? null),
            $this->stringifyScalar($closeEntry['type'] ?? null, 'unknown'),
            $context,
            $this->extractExecutionTime($context),
            closeProfile: $this->profileOf($closeEntry),
            isOrphanClose: true,
        );
    }

    private function orphanCloseId(mixed $id): string
    {
        if (is_scalar($id) && (string) $id !== '') {
            return (string) $id;
        }

        $this->orphanCloseSequence++;

        return 'orphan_close_' . (string) $this->orphanCloseSequence;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function contextOf(array $entry): array
    {
        /** @var mixed $context */
        $context = $entry['context'] ?? [];
        if (! is_array($context)) {
            return [];
        }

        $context = $this->normalizeMap($context);
        $schema = $this->schemaOf($entry);

        return $schema === null ? $context : $this->maskVolatile($context, $schema);
    }

    /**
     * @param array<array-key, mixed> $logData
     *
     * @return array<string, string>
     */
    private function typesOf(array $logData): array
    {
        $types = [];
        /** @var array<array-key, mixed> $declared */
        $declared = is_array($logData['types'] ?? null) ? $logData['types'] : [];
        /** @var mixed $schemaUrl */
        foreach ($declared as $type => $schemaUrl) {
            if (is_string($schemaUrl)) {
                $types[(string) $type] = $schemaUrl;
            }
        }

        return $types;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<array-key, mixed>|null
     */
    private function schemaOf(array $entry): array|null
    {
        if ($this->schemaDir === null) {
            return null;
        }

        /** @var mixed $schemaUrl */
        $schemaUrl = $entry['schemaUrl'] ?? $this->types[$this->stringifyScalar($entry['type'] ?? null, '')] ?? null;
        if (! is_string($schemaUrl)) {
            return null;
        }

        if (! array_key_exists($schemaUrl, $this->schemas)) {
            $this->schemas[$schemaUrl] = $this->loadSchema($schemaUrl, $this->schemaDir);
        }

        return $this->schemas[$schemaUrl];
    }

    /** @return array<array-key, mixed>|null */
    private function loadSchema(string $schemaUrl, string $schemaDir): array|null
    {
        $path = (new SchemaResolver())->resolveSchemaPath($schemaUrl, $schemaDir);
        $json = $path === null || ! is_file($path) || ! is_readable($path) ? false : file_get_contents($path);
        /** @var mixed $schema */
        $schema = $json === false ? null : json_decode($json, true);

        return is_array($schema) ? $schema : null;
    }

    /**
     * Follows nested `properties` only; `$ref`, `allOf` and `items` are not resolved.
     *
     * @param array<string, mixed>    $context
     * @param array<array-key, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function maskVolatile(array $context, array $schema): array
    {
        $properties = $schema['properties'] ?? null;
        if (! is_array($properties)) {
            return $context;
        }

        /** @var mixed $propertySchema */
        foreach ($properties as $key => $propertySchema) {
            $key = (string) $key;
            if (! array_key_exists($key, $context) || $context[$key] === null || ! is_array($propertySchema)) {
                continue;
            }

            if (($propertySchema['x-volatile'] ?? false) === true) {
                $context[$key] = self::VOLATILE_MARK;

                continue;
            }

            if (is_array($context[$key])) {
                $context[$key] = $this->maskVolatile($this->normalizeMap($context[$key]), $propertySchema);
            }
        }

        return $context;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function profileOf(array $entry): array
    {
        /** @var mixed $profile */
        $profile = $entry['profile'] ?? [];

        return is_array($profile) ? $this->normalizeMap($profile) : [];
    }

    /** @param array<string, mixed> $context */
    private function extractExecutionTime(array $context): float
    {
        $timeFields = [
            'executionTime',
            'responseTime',
            'duration',
            'processingTime',
            'connectionTime',
        ];

        foreach ($timeFields as $field) {
            if (array_key_exists($field, $context)) {
                /** @var mixed $value */
                $value = $context[$field];
                if (is_numeric($value)) {
                    return (float) $value;
                }
            }
        }

        return 0.0;
    }

    private function stringifyScalar(mixed $value, string $default): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function normalizeMap(array $values): array
    {
        if ($values === []) {
            return [];
        }

        $keys = array_map(static fn (int|string $key): string => (string) $key, array_keys($values));

        return array_combine($keys, array_values($values));
    }
}
