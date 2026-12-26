<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Visitors;

use PhpParser\Node;
use PhpParser\Node\Const_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeVisitorAbstract;
use voku\SimplePhpParser\Model\BasePHPClass;
use voku\SimplePhpParser\Model\BasePHPElement;
use voku\SimplePhpParser\Model\PHPClass;
use voku\SimplePhpParser\Model\PHPConst;
use voku\SimplePhpParser\Model\PHPDefineConstant;
use voku\SimplePhpParser\Model\PHPEnum;
use voku\SimplePhpParser\Model\PHPFunction;
use voku\SimplePhpParser\Model\PHPInterface;
use voku\SimplePhpParser\Model\PHPMethod;
use voku\SimplePhpParser\Model\PHPTrait;
use voku\SimplePhpParser\Parsers\Helper\ParserContainer;

final class ASTVisitor extends NodeVisitorAbstract
{
    /**
     * @var string|null
     */
    public ?string $fileName;

    /**
     * @var \voku\SimplePhpParser\Parsers\Helper\ParserContainer
     */
    private ParserContainer $parserContainer;

    /**
     * Constants are visited after their class and are attached by class name,
     * which anonymous classes do not have.
     *
     * @var \WeakMap<Class_, PHPClass>
     */
    private \WeakMap $anonymousClasses;

    /**
     * What was read from the source. Everything else in the container comes from reflection,
     * which describes a declaration of the source again instead of being another one.
     *
     * @var \WeakMap<BasePHPElement, true>
     */
    private \WeakMap $declarations;

    /**
     * @param \voku\SimplePhpParser\Parsers\Helper\ParserContainer $parserContainer
     */
    public function __construct(ParserContainer $parserContainer)
    {
        $this->parserContainer = $parserContainer;
        $this->anonymousClasses = new \WeakMap();
        $this->declarations = new \WeakMap();
    }

    /**
     * @param \PhpParser\Node $node
     *
     */
    public function enterNode(Node $node): Node
    {
        switch (true) {
            case $node instanceof Function_:

                $function = new PHPFunction($this->parserContainer);
                $function->file = $this->fileName;
                $function = $function->readObjectFromPhpNode($node);
                $this->propagateFileName($function);
                $this->keepEarlierDeclaration($function, $this->parserContainer->getFunctions()[$function->name] ?? null);
                $this->parserContainer->addFunction($function);

                break;

            case $node instanceof Const_:

                $constant = new PHPConst($this->parserContainer);
                $constant->file = $this->fileName;
                $constant = $constant->readObjectFromPhpNode($node);
                $this->propagateFileName($constant);
                if ($constant->parentName === null) {
                    $this->keepEarlierDeclaration($constant, $this->parserContainer->getConstants()[$constant->name] ?? null);
                    $this->parserContainer->addConstant($constant);

                    break;
                }

                if ($constant->parentName === '') {
                    $classNode = $node->getAttribute('parent')?->getAttribute('parent');
                    $owner = $classNode instanceof Class_ ? $this->anonymousClasses[$classNode] ?? null : null;
                } else {
                    $owner = $this->parserContainer->getClass($constant->parentName)
                        ?? $this->parserContainer->getEnum($constant->parentName)
                        ?? $this->parserContainer->getInterface($constant->parentName)
                        ?? $this->parserContainer->getTrait($constant->parentName);
                }

                if ($owner !== null) {
                    $this->keepEarlierDeclaration($constant, $owner->constants[$constant->name] ?? null);
                    $owner->constants[$constant->name] = $constant;
                }

                break;

            case $node instanceof FuncCall:

                if (
                    $node->name instanceof Node\Name
                    &&
                    \strtolower($node->name->toString()) === 'define'
                    &&
                    // define(...$args) and define(...) name no constant
                    ($node->args[0] ?? null) instanceof Node\Arg
                    &&
                    !$node->args[0]->unpack
                    &&
                    ($node->args[1] ?? null) instanceof Node\Arg
                ) {
                    $constant = new PHPDefineConstant($this->parserContainer);
                    $constant->file = $this->fileName;
                    $constant = $constant->readObjectFromPhpNode($node);
                    $this->propagateFileName($constant);
                    $this->keepEarlierDeclaration($constant, $this->parserContainer->getConstants()[$constant->name] ?? null);
                    $this->parserContainer->addConstant($constant);
                }

                break;

            case $node instanceof Interface_:

                $interface = new PHPInterface($this->parserContainer);
                $interface->file = $this->fileName;
                $interface = $interface->readObjectFromPhpNode($node);
                $this->propagateFileName($interface);
                $this->keepEarlierDeclaration($interface, $this->parserContainer->getInterface($interface->name));
                $this->parserContainer->addInterface($interface);

                break;

            case $node instanceof Trait_:

                $trait = new PHPTrait($this->parserContainer);
                $trait->file = $this->fileName;
                $trait = $trait->readObjectFromPhpNode($node);
                $this->propagateFileName($trait);
                $this->keepEarlierDeclaration($trait, $this->parserContainer->getTrait($trait->name));
                $this->parserContainer->addTrait($trait);

                break;

            case $node instanceof Class_:

                $class = new PHPClass($this->parserContainer);
                $class->file = $this->fileName;
                $class = $class->readObjectFromPhpNode($node);
                $this->propagateFileName($class);
                $this->keepEarlierDeclaration($class, $this->parserContainer->getClass($class->name));
                $this->parserContainer->addClass($class);
                if ($class->name === '') {
                    $this->anonymousClasses[$node] = $class;
                }

                break;

            case $node instanceof Enum_:

                $enum = new PHPEnum($this->parserContainer);
                $enum->file = $this->fileName;
                $enum = $enum->readObjectFromPhpNode($node);
                $this->propagateFileName($enum);
                $this->keepEarlierDeclaration($enum, $this->parserContainer->getEnum($enum->name));
                $this->parserContainer->addEnum($enum);

                break;

            default:

                // DEBUG
                //\var_dump($node);

                break;
        }

        return $node;
    }

    private function keepEarlierDeclaration(BasePHPElement $element, ?BasePHPElement $existing): void
    {
        $this->declarations[$element] = true;

        if ($existing !== null && isset($this->declarations[$existing])) {
            // move the list, so that it is not copied for every declaration
            $declarations = $existing->earlierDeclarations;
            $existing->earlierDeclarations = [];
            $declarations[] = $existing;
            $element->earlierDeclarations = $declarations;
        }
    }

    private function propagateFileName(BasePHPElement $element): void
    {
        if ($element->file === null) {
            $element->file = $this->fileName;
        }

        if ($element instanceof PHPMethod) {
            foreach ($element->earlierDeclarations as $earlierDeclaration) {
                $this->propagateFileName($earlierDeclaration);
            }
        }

        if ($element instanceof PHPFunction) {
            foreach ($element->parameters as $parameter) {
                $this->propagateFileName($parameter);
            }
        }

        if (!$element instanceof BasePHPClass) {
            return;
        }

        foreach ($element->properties as $property) {
            $this->propagateFileName($property);
        }

        foreach ($element->constants as $constant) {
            $this->propagateFileName($constant);
        }

        foreach ($element->methods as $method) {
            $this->propagateFileName($method);
        }
    }

    /**
     * @param \voku\SimplePhpParser\Model\PHPInterface $interface
     *
     * @return string[]
     *
     * @psalm-return class-string[]
     */
    public function combineParentInterfaces($interface): array
    {
        return $this->collectParentInterfaces($interface, []);
    }

    /**
     * @param \voku\SimplePhpParser\Model\PHPInterface $interface
     * @param array<string, true>                         $visited  interfaces already expanded on this path
     *
     * @return string[]
     *
     * @psalm-return class-string[]
     */
    private function collectParentInterfaces($interface, array $visited): array
    {
        // init
        $parents = [];

        if (empty($interface->parentInterfaces)) {
            return $parents;
        }

        // A source that makes an interface extend itself (directly or through a partner) must not recurse forever.
        $visited[(string) $interface->name] = true;

        foreach ($interface->parentInterfaces as $parentInterface) {
            $parents[] = $parentInterface;

            $phpCodeParentInterfaces = $this->parserContainer->getInterface($parentInterface);
            if ($phpCodeParentInterfaces !== null && !isset($visited[(string) $phpCodeParentInterfaces->name])) {
                foreach ($this->collectParentInterfaces($phpCodeParentInterfaces, $visited) as $value) {
                    $parents[] = $value;
                }
            }
        }

        return $parents;
    }

    /**
     * @param \voku\SimplePhpParser\Model\PHPClass $class
     *
     * @return class-string[]
     */
    public function combineImplementedInterfaces($class): array
    {
        return $this->collectImplementedInterfaces($class, []);
    }

    /**
     * @param \voku\SimplePhpParser\Model\PHPClass $class
     * @param array<string, true>                    $visited  classes already expanded on this path
     *
     * @return class-string[]
     */
    private function collectImplementedInterfaces($class, array $visited): array
    {
        // init
        $interfaces = [];

        // A source that makes a class extend itself (directly or through a partner) must not recurse forever.
        $visited[(string) $class->name] = true;

        foreach ($class->interfaces as $interface) {
            $interfaces[] = $interface;

            $phpCodeInterfaces = $this->parserContainer->getInterface($interface);
            if ($phpCodeInterfaces !== null) {
                foreach ($phpCodeInterfaces->parentInterfaces as $parentInterface) {
                    $interfaces[] = $parentInterface;
                }
            }
        }

        if ($class->parentClass !== null) {
            $parentClass = $this->parserContainer->getClass($class->parentClass);
            if ($parentClass !== null && !isset($visited[(string) $parentClass->name])) {
                $interfaces = \array_merge($interfaces, $this->collectImplementedInterfaces($parentClass, $visited));
            }
        }

        /** @var class-string[] $interfaces */
        $interfaces = \array_values(\array_unique($interfaces));

        return $interfaces;
    }
}
