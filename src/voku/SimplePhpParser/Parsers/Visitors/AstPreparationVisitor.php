<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Visitors;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeVisitorAbstract;

/**
 * Single-pass replacement for ParentConnector + PhpDocContextConnector that
 * additionally records, in pre-order, every node ASTVisitor reacts to.
 *
 * Model extraction has to run after name resolution finished, so it cannot
 * share the traversal; but it only ever looks at a handful of node types.
 * Replaying the recorded candidates spares the second full tree walk.
 *
 * The public AST gets `parent` and `phpDocContext` on every node. Parent links make
 * the whole tree cyclic, so it can only be freed by the garbage collector, which is
 * expensive for ASTs. Internal model extraction therefore asks for just the links the
 * models read and drops them again through releaseParentLinks(), after which the AST
 * is freed by plain reference counting.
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
     * @var Node[]
     */
    private array $candidates = [];

    /**
     * @var Node[]
     */
    private array $linkedNodes = [];

    public function __construct(private readonly bool $forModelExtraction = false)
    {
    }

    /**
     * @param array<int, Node> $nodes
     */
    public function beforeTraverse(array $nodes)
    {
        $this->stack = [];
        $this->candidates = [];
        $this->linkedNodes = [];
        $this->contexts = [PhpDocContextConnector::createContext('', $nodes)];

        return null;
    }

    public function enterNode(Node $node): Node
    {
        if ($this->forModelExtraction) {
            $this->prepareForModelExtraction($node);

            return $node;
        }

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

        return $node;
    }

    /**
     * @return null
     */
    public function leaveNode(Node $node)
    {
        if ($this->forModelExtraction) {
            if ($node instanceof Namespace_) {
                \array_pop($this->contexts);
            }

            return null;
        }

        \array_pop($this->stack);
        \array_pop($this->contexts);

        return null;
    }

    /**
     * The nodes ASTVisitor reacts to; only recorded for model extraction.
     *
     * @return Node[]
     */
    public function getCandidates(): array
    {
        return $this->candidates;
    }

    /**
     * Break the reference cycles created for model extraction.
     */
    public function releaseParentLinks(): void
    {
        foreach ($this->linkedNodes as $node) {
            $node->setAttribute('parent', null);
        }

        $this->linkedNodes = [];
        $this->candidates = [];
    }

    private function prepareForModelExtraction(Node $node): void
    {
        if ($node instanceof Node\Expr) {
            if ($node instanceof FuncCall) {
                $this->candidates[] = $node;
            }

            return;
        }

        if ($node instanceof Node\Const_) {
            $this->candidates[] = $node;

            return;
        }

        if (!$node instanceof Node\Stmt) {
            return;
        }

        if ($node instanceof ClassLike) {
            $this->candidates[] = $node;
            $this->linkChildren($node, $node->stmts);
        } elseif ($node instanceof ClassMethod || $node instanceof Property) {
            $node->setAttribute('phpDocContext', $this->contexts[\count($this->contexts) - 1]);
        } elseif ($node instanceof Function_) {
            $this->candidates[] = $node;
            $node->setAttribute('phpDocContext', $this->contexts[\count($this->contexts) - 1]);
        } elseif ($node instanceof ClassConst || $node instanceof Const_) {
            $this->linkChildren($node, $node->consts);
        } elseif ($node instanceof Namespace_) {
            $this->contexts[] = PhpDocContextConnector::createContext($node->name?->toString() ?? '', $node->stmts);
            $this->linkChildren($node, $node->stmts);

            // define() derives its namespace from the grandparent, so only calls
            // directly below a namespace-level statement need their parent.
            foreach ($node->stmts as $statement) {
                foreach ($statement->getSubNodeNames() as $subNodeName) {
                    $subNode = $statement->{$subNodeName};
                    foreach (\is_array($subNode) ? $subNode : [$subNode] as $child) {
                        if ($child instanceof FuncCall) {
                            $this->linkChildren($statement, [$child]);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param Node[] $children
     */
    private function linkChildren(Node $parent, array $children): void
    {
        foreach ($children as $child) {
            $child->setAttribute('parent', $parent);
            $this->linkedNodes[] = $child;
        }
    }
}
