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
use PhpParser\NodeVisitor\NameResolver;

/**
 * Prepares an AST for model extraction in one walk: resolves names, attaches the PHPDoc
 * contexts and records, in pre-order, every node ASTVisitor reacts to.
 *
 * Model extraction has to run after name resolution finished, so it cannot
 * share the walk; but it only ever looks at a handful of node types.
 * Replaying the recorded candidates spares the second full tree walk.
 *
 * Parent links make an AST cyclic, so that it can only be freed by the garbage collector,
 * which is expensive for ASTs. This only sets the links the models read and drops them
 * again through releaseParentLinks(), after which the AST is freed by plain
 * reference counting. The public AST is prepared by AstPreparationVisitor instead.
 *
 * NameResolver changes nodes in place and replaces none, so it needs no NodeTraverser,
 * whose support for replacing nodes costs more than the visitors do.
 *
 * @internal
 */
final class ModelAstPreparation
{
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

    public function __construct(private readonly NameResolver $nameResolver)
    {
    }

    /**
     * @param array<int, Node> $nodes
     */
    public function prepare(array $nodes): void
    {
        $this->candidates = [];
        $this->linkedNodes = [];
        $this->contexts = [PhpDocContextConnector::createContext('', $nodes)];
        $this->nameResolver->beforeTraverse($nodes);

        foreach ($nodes as $node) {
            $this->visit($node);
        }
    }

    /**
     * The nodes ASTVisitor reacts to.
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

    private function visit(Node $node): void
    {
        if (
            $node instanceof FuncCall
            || $node instanceof ClassLike
            || $node instanceof Function_
            || $node instanceof Node\Const_
        ) {
            $this->candidates[] = $node;
        }

        if ($node instanceof Node\Stmt) {
            $this->prepareStatement($node);
        }

        $this->nameResolver->enterNode($node);

        foreach ($node->getSubNodeNames() as $subNodeName) {
            $subNode = $node->{$subNodeName};
            if ($subNode instanceof Node) {
                if (!self::isLeaf($subNode)) {
                    $this->visit($subNode);
                }
            } elseif (\is_array($subNode)) {
                foreach ($subNode as $child) {
                    if ($child instanceof Node && !self::isLeaf($child)) {
                        $this->visit($child);
                    }
                }
            }
        }

        if ($node instanceof Namespace_) {
            \array_pop($this->contexts);
        }
    }

    /**
     * Names are resolved through the node that contains them.
     */
    private static function isLeaf(Node $node): bool
    {
        return $node instanceof Node\Identifier || $node instanceof Node\Name;
    }

    private function prepareStatement(Node\Stmt $node): void
    {
        if ($node instanceof ClassMethod || $node instanceof Property || $node instanceof Function_) {
            $node->setAttribute('phpDocContext', $this->contexts[\count($this->contexts) - 1]);
        } elseif ($node instanceof ClassLike) {
            $this->linkChildren($node, $node->stmts);
        } elseif ($node instanceof ClassConst || $node instanceof Const_) {
            $this->linkChildren($node, $node->consts);
        } elseif ($node instanceof Namespace_) {
            // Nested namespaces are an error php-parser recovers from without giving them statements.
            $statements = (array) $node->stmts;
            $this->contexts[] = PhpDocContextConnector::createContext($node->name?->toString() ?? '', $statements);
            $this->linkChildren($node, $statements);
            foreach ($statements as $statement) {
                $this->linkDirectCalls($statement);
            }
        }
    }

    /**
     * define() derives its namespace from the grandparent, so only calls directly
     * below a namespace-level statement need their parent.
     */
    private function linkDirectCalls(Node\Stmt $statement): void
    {
        foreach ($statement->getSubNodeNames() as $subNodeName) {
            $subNode = $statement->{$subNodeName};
            foreach (\is_array($subNode) ? $subNode : [$subNode] as $child) {
                if ($child instanceof FuncCall) {
                    $this->linkChildren($statement, [$child]);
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
