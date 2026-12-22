<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Visitors;

use PhpParser\Node;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeVisitorAbstract;

/**
 * Single-pass replacement for ParentConnector + PhpDocContextConnector, for the AST that
 * PhpCodeParser::getAstFromString() returns: `parent` and `phpDocContext` on every node.
 *
 * Model extraction uses ModelAstPreparation, which sets only what the models read.
 *
 * @internal
 */
final class AstPreparationVisitor extends NodeVisitorAbstract
{
    /**
     * @var Node[]
     */
    private array $stack = [];

    /**
     * @var \phpDocumentor\Reflection\Types\Context[]
     */
    private array $contexts = [];

    /**
     * @param array<int, Node> $nodes
     */
    public function beforeTraverse(array $nodes)
    {
        $this->stack = [];
        $this->contexts = [PhpDocContextConnector::createContext('', $nodes)];

        return null;
    }

    /**
     * @return null
     */
    public function enterNode(Node $node)
    {
        $stackCount = \count($this->stack);
        if ($stackCount > 0) {
            $node->setAttribute('parent', $this->stack[$stackCount - 1]);
        }
        $this->stack[] = $node;

        if ($node instanceof Namespace_) {
            $context = PhpDocContextConnector::createContext($node->name?->toString() ?? '', $node->stmts);
        } else {
            $context = $this->contexts[\count($this->contexts) - 1];
        }
        $this->contexts[] = $context;
        $node->setAttribute('phpDocContext', $context);

        return null;
    }

    /**
     * @return null
     */
    public function leaveNode(Node $node)
    {
        \array_pop($this->stack);
        \array_pop($this->contexts);

        return null;
    }
}
