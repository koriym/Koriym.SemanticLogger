<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree;

use JsonException;
use Koriym\SemanticLogger\LogJson;
use Koriym\SemanticLogger\LogRendererInterface;
use Koriym\SemanticLogger\Stree\Exception\RuntimeException;
use Override;

use function array_filter;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function explode;
use function implode;
use function is_array;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

final class TreeRenderer implements LogRendererInterface
{
    private const TREE_VERTICAL = '│';
    private const TREE_BRANCH = '├';
    private const TREE_LAST = '└';
    private const TREE_HORIZONTAL = '─';
    private const TREE_SPACE = ' ';

    public function __construct(
        private readonly RenderConfig $config = new RenderConfig(false, 0.0, 5),
    ) {
    }

    /** @throws JsonException A log nested deeper than the 512 levels stree reads a log file with. */
    #[Override]
    public function render(LogJson $log): string
    {
        // Decoded as stree decodes a log file: toArray() keeps a context's nested objects as
        // stdClass, which the tree does not walk. Links are not drawn, so a malformed one stays out.
        $document = $log->jsonSerialize();
        unset($document['links']);
        $logData = json_decode(json_encode($document, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($logData));

        return $this->renderTree($logData);
    }

    /**
     * @param array<array-key, mixed> $logData A decoded JSON object; numeric property names arrive as int keys.
     *
     * @throws RuntimeException A document without a `log` list.
     */
    public function renderTree(array $logData): string
    {
        /** @var list<string> $lines */
        $lines = [];
        foreach ((new LogDataParser($this->config->schemaDir))->parseLogData($logData) as $topLevelNode) {
            $this->renderTopLevelNode($topLevelNode, $lines);
        }

        return implode("\n", $lines);
    }

    /**
     * A top-level node sits flush-left, with no branch of its own.
     *
     * @param list<string> $lines
     */
    private function renderTopLevelNode(TreeNode $node, array &$lines): void
    {
        if (! $this->meetsThreshold($node)) {
            return;
        }

        foreach (explode("\n", $node->getDisplayLine($this->config)) as $line) {
            $lines[] = $line;
        }

        $this->renderBelow($node, $lines, '');
    }

    /**
     * The node's children, then its close.
     *
     * @param list<string> $lines
     */
    private function renderBelow(TreeNode $node, array &$lines, string $prefix): void
    {
        $children = array_values(array_filter($node->children, $this->meetsThreshold(...)));
        if ($this->config->showFullTree) {
            $this->renderFullModeLeaves($node, $lines, $prefix, $children !== [] || $node->closeType !== null);
            foreach ($children as $child) {
                $this->renderNode($child, $lines, $prefix, false);
            }

            $this->renderFullModeClose($node, $lines, $prefix);

            return;
        }

        $closeLine = $node->getCloseLine();
        $lastIndex = count($children) - 1;
        foreach ($children as $i => $child) {
            $this->renderNode($child, $lines, $prefix, $i === $lastIndex && $closeLine === '');
        }

        if ($closeLine !== '') {
            $this->addBranch($lines, $prefix, true, $closeLine);
        }
    }

    /** @param list<string> $lines */
    private function renderNode(TreeNode $node, array &$lines, string $prefix, bool $isLast): void
    {
        $this->renderBelow($node, $lines, $this->addBranch($lines, $prefix, $isLast, $node->getDisplayLine($this->config)));
    }

    /** A node is drawn when it, or a node below it, took at least the threshold. */
    private function meetsThreshold(TreeNode $node): bool
    {
        if ($this->config->timeThreshold <= 0 || $node->executionTime >= $this->config->timeThreshold) {
            return true;
        }

        foreach ($node->children as $child) {
            if ($this->meetsThreshold($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $lines
     * @param string       $text  Lines after the first are continuations, indented under the branch
     *
     * @return string The prefix for what hangs below this branch
     */
    private function addBranch(array &$lines, string $prefix, bool $isLast, string $text): string
    {
        $below = $prefix . ($isLast ? self::TREE_SPACE : self::TREE_VERTICAL) . self::TREE_SPACE . self::TREE_SPACE . self::TREE_SPACE;
        $textLines = explode("\n", $text);
        $lines[] = $prefix . ($isLast ? self::TREE_LAST : self::TREE_BRANCH) . self::TREE_HORIZONTAL . self::TREE_HORIZONTAL . ' ' . $textLines[0];
        foreach (array_slice($textLines, 1) as $continuation) {
            $lines[] = $below . $continuation;
        }

        return $below;
    }

    /**
     * In full mode, every context key is a leaf under the node.
     *
     * @param list<string> $lines
     */
    private function renderFullModeLeaves(TreeNode $node, array &$lines, string $prefix, bool $hasMoreBelow): void
    {
        $leaves = (new SignalExtractor())->expandFull($node->context, '', $this->config->maxLines);
        $lastIndex = count($leaves) - 1;
        foreach ($leaves as $i => $leaf) {
            $this->addBranch($lines, $prefix, $i === $lastIndex && ! $hasMoreBelow, $leaf);
        }
    }

    /**
     * In full mode the close keeps its own branch, with its context and profile below it.
     *
     * @param list<string> $lines
     */
    private function renderFullModeClose(TreeNode $node, array &$lines, string $prefix): void
    {
        if ($node->closeType === null) {
            return;
        }

        $extractor = new SignalExtractor();
        $closeLeaves = $extractor->expandFull($node->closeContext, '', $this->config->maxLines);
        // A profile holds the wall time and per-run artifact paths only.
        $profileLeaves = $this->config->snapshot ? [] : $extractor->expandFull($node->closeProfile, '', $this->config->maxLines);

        $closePrefix = $this->addBranch($lines, $prefix, true, 'close ' . $node->closeType);
        $lastIndex = count($closeLeaves) - 1;
        foreach ($closeLeaves as $i => $leaf) {
            $this->addBranch($lines, $closePrefix, $i === $lastIndex && $profileLeaves === [], $leaf);
        }

        if ($profileLeaves === []) {
            return;
        }

        $lines[] = $closePrefix . self::TREE_LAST . self::TREE_HORIZONTAL . self::TREE_HORIZONTAL . ' profile';
        $profilePrefix = $closePrefix . self::TREE_SPACE . self::TREE_SPACE . self::TREE_SPACE;
        $lastIndex = count($profileLeaves) - 1;
        foreach ($profileLeaves as $i => $leaf) {
            $this->addBranch($lines, $profilePrefix, $i === $lastIndex, $leaf);
        }
    }
}
