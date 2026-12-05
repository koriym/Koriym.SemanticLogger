<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree;

interface NodeFormatterInterface
{
    /**
     * Return the display line for this node.
     *
     * Each line after a "\n" is placed under the first with the indentation of the node's children.
     */
    public function format(TreeNode $node, RenderConfig $config): string;
}
