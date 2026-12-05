<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree;

use Koriym\SemanticLogger\Stree\Exception\NegativeMaxDepth;
use Koriym\SemanticLogger\Stree\Exception\RuntimeException;
use Koriym\SemanticLogger\Stree\Exception\SchemaDirNotFound;
use Koriym\SemanticLogger\Stree\Exception\SchemaDirWithoutSnapshot;
use Koriym\SemanticLogger\Stree\Exception\SnapshotWithThreshold;
use Koriym\SemanticLogger\Stree\Exception\UnknownCharset;

use function in_array;
use function is_dir;

final class RenderConfig
{
    private const CHARSETS = ['unicode', 'ascii'];

    /**
     * @param bool                   $showFullTree  Show full tree with all context keys as leaves
     * @param float                  $timeThreshold Show only the nodes that took at least this many seconds, with their ancestors (0 = all)
     * @param int                    $maxLines      Lines shown of a multi-line value in the full tree (0 = no limit)
     * @param bool                   $showValues    Opt-in flag for formatters that may render values (default: false)
     * @param FormatterRegistry|null $formatters    Optional registry of per-type formatters (overrides SignalExtractor)
     * @param bool                   $snapshot      Omit per-run values (execution times, close profiles) so the same operation renders byte-identical output; formatters should honor it too
     * @param string|null            $schemaDir     Context schemas whose `"x-volatile": true` values render as `[volatile]` in snapshot output
     * @param string                 $charset       Branch glyphs: `unicode` (`├──`) or `ascii` (`+--`, as `tree -A`)
     * @param int                    $maxDepth      Levels drawn, top-level nodes being level 1; the children below the last level are folded into a count (0 = all)
     *
     * @throws RuntimeException An option combination that cannot be rendered, a schema directory that does not exist, an unknown charset or a negative depth.
     *
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
     */
    public function __construct(
        public readonly bool $showFullTree,
        public readonly float $timeThreshold,
        public readonly int $maxLines,
        public readonly bool $showValues = false,
        public readonly FormatterRegistry|null $formatters = null,
        public readonly bool $snapshot = false,
        public readonly string|null $schemaDir = null,
        public readonly string $charset = 'unicode',
        public readonly int $maxDepth = 0,
    ) {
        if (! in_array($charset, self::CHARSETS, true)) {
            throw new UnknownCharset($charset);
        }

        if ($maxDepth < 0) {
            throw new NegativeMaxDepth($maxDepth);
        }

        if ($snapshot && $timeThreshold > 0) {
            throw new SnapshotWithThreshold($timeThreshold);
        }

        if ($schemaDir === null) {
            return;
        }

        if (! $snapshot) {
            throw new SchemaDirWithoutSnapshot($schemaDir);
        }

        if (! is_dir($schemaDir)) {
            throw new SchemaDirNotFound($schemaDir);
        }
    }
}
