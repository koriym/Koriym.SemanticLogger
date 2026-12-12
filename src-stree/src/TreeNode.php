<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree;

use function explode;
use function implode;
use function sprintf;
use function strlen;
use function substr;

/**
 * A node of the render tree, as a formatter receives it. Immutable: its children and close are
 * given at construction.
 */
final class TreeNode
{
    /** @var 'Failed'|'unclosed'|'' */
    public readonly string $status;

    /**
     * @param array<array-key, mixed> $context
     * @param list<TreeNode>          $children
     * @param array<array-key, mixed> $closeContext
     * @param array<array-key, mixed> $closeProfile
     * @param bool                    $isEvent       A point recorded inside its parent
     * @param bool                    $isOrphanClose A close whose open is not in the log
     *
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
     * @SuppressWarnings("PHPMD.ExcessiveParameterList")
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly array $context,
        public readonly float $executionTime = 0.0,
        public readonly array $children = [],
        public readonly string|null $closeType = null,
        public readonly array $closeContext = [],
        public readonly array $closeProfile = [],
        public readonly bool $isEvent = false,
        public readonly bool $isOrphanClose = false,
    ) {
        $this->status = $this->statusOf();
    }

    /** @return 'Failed'|'unclosed'|'' */
    private function statusOf(): string
    {
        if ($this->closeType === null) {
            return $this->isEvent || $this->isOrphanClose ? '' : 'unclosed';
        }

        if ((new SignalExtractor())->hasFailureIndicator($this->closeContext)) {
            return 'Failed';
        }

        foreach ($this->children as $child) {
            if ($child->status === 'Failed') {
                return 'Failed';
            }
        }

        return '';
    }

    public function getDisplayName(): string
    {
        return $this->stripOpenSuffix($this->type);
    }

    /** @internal */
    public function getDisplayLine(RenderConfig|null $config = null): string
    {
        if ($config !== null) {
            $formatter = $config->formatters?->get($this->type);
            if ($formatter !== null) {
                // The renderer's markers stay on the open line whatever the formatter writes.
                $lines = explode("\n", $formatter->format($this, $config), 2);
                $lines[0] .= $this->markers();

                return implode("\n", $lines);
            }
        }

        $extractor = new SignalExtractor();
        $timeDisplay = $this->formatExecutionTime();
        $line = $this->genericDisplayLine($extractor);

        if ($this->executionTime > 0.0 && $config?->snapshot !== true) {
            $line .= ' [' . $timeDisplay . ']';
        }

        return $line . $this->markers();
    }

    /** The status (`: unclosed`) and the `[event]` / `[orphan close]` marker. */
    private function markers(): string
    {
        $markers = $this->status === '' ? '' : ' : ' . $this->status;
        if ($this->isEvent) {
            return $markers . ' [event]';
        }

        return $this->isOrphanClose ? $markers . ' [orphan close]' : $markers;
    }

    private function genericDisplayLine(SignalExtractor $extractor): string
    {
        $displayType = $this->stripOpenSuffix($this->type);
        $parts = [$displayType];

        $signals = $extractor->extractSignals($this->context);
        if ($signals !== '') {
            $parts[] = $signals;
        }

        return implode(' ', $parts);
    }

    /**
     * The close entry as one line: its type, then the close-diff signals (keys that differ
     * from open or are new in close). Empty only when the node never closed.
     *
     * @internal
     */
    public function getCloseLine(): string
    {
        if ($this->closeType === null) {
            return '';
        }

        $signals = (new SignalExtractor())->extractCloseDiff($this->context, $this->closeContext);
        if ($signals === '') {
            return $this->closeType;
        }

        return $this->closeType . ' ' . $signals;
    }

    private function stripOpenSuffix(string $type): string
    {
        if ($this->closeType === null) {
            return $type;
        }

        $suffix = '_open';
        $len = strlen($suffix);
        if (strlen($type) > $len && substr($type, -$len) === $suffix) {
            return substr($type, 0, -$len);
        }

        return $type;
    }

    private function formatExecutionTime(): string
    {
        if ($this->executionTime < 0.001) {
            return sprintf('%.1fμs', $this->executionTime * 1_000_000.0);
        }

        if ($this->executionTime < 1.0) {
            return sprintf('%.1fms', $this->executionTime * 1000.0);
        }

        return sprintf('%.1fs', $this->executionTime);
    }
}
