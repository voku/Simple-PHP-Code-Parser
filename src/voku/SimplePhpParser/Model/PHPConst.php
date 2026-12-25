<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Model;

use PhpParser\Node;
use PhpParser\Node\Const_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Const_ as ConstStatement;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeAbstract;
use ReflectionClassConstant;
use voku\SimplePhpParser\Parsers\Helper\Utils;

class PHPConst extends BasePHPElement
{
    use PHPDocElement;

    public ?string $parentName = null;

    /**
     * null if the value is null or unknown; $type is only null in the latter case.
     *
     * An enum case is only known with reflection enrichment.
     *
     * @var array|bool|float|int|string|\UnitEnum|null
     *
     * @phpstan-var scalar|array<mixed>|\UnitEnum|null
     */
    public $value;

    public ?string $visibility = null;

    public ?bool $is_final = null;

    public ?string $type = null;

    /**
     * Type from the constant's native type declaration (PHP 8.3+).
     */
    public ?string $typeFromDeclaration = null;

    /**
     * PHP 8.0+ attributes on this constant.
     *
     * @var PHPAttribute[]
     */
    public array $attributes = [];

    /**
     * @param Const_ $node
     * @param null   $dummy
     *
     * @return $this
     */
    public function readObjectFromPhpNode($node, $dummy = null): self
    {
        $this->prepareNode($node);

        $this->name = $this->getConstantFQN($node, $node->name->name);

        $parentNode = $node->getAttribute('parent');

        $value = $this->readValueFromPhpNode($node, $parentNode instanceof ClassConst ? $parentNode->getAttribute('parent') : null);
        $this->value = $value !== Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER ? $value : null;

        // The PHPDoc comment and attributes belong to the `const` statement, which one
        // constant owns exclusively only when it is the statement's single item.
        $this->prepareSourceRange(
            ($parentNode instanceof ClassConst || $parentNode instanceof ConstStatement) && \count($parentNode->consts) === 1
                ? $parentNode
                : null
        );

        if ($parentNode instanceof ClassConst) {
            if ($parentNode->type !== null) {
                $this->type = Utils::typeNodeToString($parentNode->type);
            }

            if ($parentNode->isPrivate()) {
                $this->visibility = 'private';
            } elseif ($parentNode->isProtected()) {
                $this->visibility = 'protected';
            } else {
                $this->visibility = 'public';
            }

            $this->is_final = $parentNode->isFinal();

            $this->parentName = self::getFQN($parentNode->getAttribute('parent'));

            // Typed class constants (PHP 8.3+)
            if ($parentNode->type !== null) {
                $typeDeclStr = Utils::typeNodeToString($parentNode->type);
                if ($typeDeclStr !== null) {
                    $this->typeFromDeclaration = $typeDeclStr;
                }
            }

            // Extract PHP 8.0+ attributes (only if not already populated by reflection)
            if (empty($this->attributes) && !empty($parentNode->attrGroups)) {
                $this->attributes = Utils::extractAttributesFromAstNode($parentNode->attrGroups, $this->parserContainer);
            }
        }

        if ($this->type === null) {
            $this->type = self::typeOfValue($node->value, $value);
        }

        // php-parser attaches the docblock to the `const` statement.
        $this->collectTags($node->getDocComment() === null && $parentNode instanceof Node ? $parentNode : $node);

        if ($node->getAttribute('parent') instanceof ClassConst) {
            $this->parentName = static::getFQN($node->getAttribute('parent')->getAttribute('parent'));
        }

        return $this;
    }

    /**
     * @param ReflectionClassConstant $constant
     *
     * @return $this
     */
    public function readObjectFromReflection($constant): self
    {
        $this->name = $constant->getName();

        $file = $constant->getDeclaringClass()->getFileName();
        if ($file) {
            $this->file = $file;
        }

        try {
            /** @psalm-suppress InvalidPropertyAssignmentValue - upstream phpdoc error ? */
            $this->value = $constant->getValue();
        } catch (\Error $e) {
            // ReflectionClassConstant::getValue() enforces the constant's
            // visibility against the *calling* class scope (here: this
            // class, not the reflected one), so private/protected constants
            // reflected from outside their declaring class throw instead of
            // returning a value. There is no accessibility bypass for
            // constants, so fall back to an unresolved value rather than
            // aborting the whole reflection pass.
            $this->value = null;
        }

        $this->type = Utils::normalizePhpType(\gettype($this->value));

        if ($constant->isPrivate()) {
            $this->visibility = 'private';
        } elseif ($constant->isProtected()) {
            $this->visibility = 'protected';
        } else {
            $this->visibility = 'public';
        }

        if (\method_exists($constant, 'isFinal')) {
            $this->is_final = $constant->isFinal();
        }

        // Typed class constants (PHP 8.3+)
        if (\method_exists($constant, 'getType')) {
            $reflType = $constant->getType();
            if ($reflType !== null) {
                $this->typeFromDeclaration = (string) $reflType;
            }
        }

        // Extract PHP 8.0+ attributes
        $this->attributes = Utils::extractAttributesFromReflection($constant);

        $this->collectTagsFromDocComment((string) $constant->getDocComment());

        return $this;
    }

    /**
     * @return mixed Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER if the value is unknown
     */
    private function readValueFromPhpNode(Const_ $node, mixed $classNode): mixed
    {
        $className = $classNode instanceof ClassLike ? self::getFQN($classNode) : '';

        // In a trait, "self" is the class that uses it.
        $classStr = $className === '' || $classNode instanceof Trait_ ? null : $className;
        $value = Utils::getPhpParserValueFromNode($node, $classStr, $this->parserContainer);
        if ($value !== Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER || !$this->reflectionEnrichmentEnabled()) {
            return $value;
        }

        // Never load the class here: whether that is safe has been decided for the whole class.
        if (!\class_exists($className, false) && !\interface_exists($className, false)) {
            return $value;
        }

        try {
            return (new ReflectionClassConstant($className, $this->name))->getValue();
        } catch (\Throwable) {
            // The loaded class is another version of it, or evaluating the constant fails.
            return $value;
        }
    }

    protected function getConstantFQN(NodeAbstract $node, string $nodeName): string
    {
        $parent = $node->getAttribute('parent');
        $parentParentNode = $parent ? $parent->getAttribute('parent') : null;

        if (
            $parentParentNode instanceof Namespace_
            &&
            $parentParentNode->name instanceof Name
        ) {
            $namespace = '\\' . $parentParentNode->name->toString() . '\\';
        } else {
            $namespace = '';
        }

        return $namespace . $nodeName;
    }
}
