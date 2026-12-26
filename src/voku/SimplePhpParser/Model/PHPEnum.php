<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Model;

use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use ReflectionClass;
use ReflectionEnum;
use voku\SimplePhpParser\Parsers\Helper\Utils;

class PHPEnum extends BasePHPClass
{
    /**
     * @phpstan-var class-string
     */
    public string $name;

    /**
     * Backing type of the enum (e.g. 'string', 'int'), or null for unit enums.
     */
    public ?string $scalarType = null;

    /**
     * @var string[]
     *
     * @phpstan-var class-string[]
     */
    public array $interfaces = [];

    /**
     * Enum cases, keyed by case name. Value is the backing value (string|int) or null for unit enum cases.
     *
     * @var array<string, string|int|null>
     */
    public array $cases = [];

    /**
     * Rich enum-case models keyed by case name. The legacy $cases map remains
     * available for consumers that only need the backing value.
     *
     * @var array<string, PHPEnumCase>
     */
    public array $caseDetails = [];

    /**
     * @param Enum_ $node
     * @param null  $dummy
     *
     * @return $this
     */
    public function readObjectFromPhpNode($node, $dummy = null): self
    {
        $this->prepareNode($node);

        $this->name = static::getFQN($node);

        // Enums are implicitly final and cannot be abstract or anonymous.
        $this->is_final = true;
        $this->is_abstract = false;
        $this->is_anonymous = false;

        if ($node->scalarType !== null) {
            $this->scalarType = $node->scalarType->toString();
        }

        // Extract PHP 8.0+ attributes
        if (!empty($node->attrGroups)) {
            $this->attributes = Utils::extractAttributesFromAstNode($node->attrGroups, $this->parserContainer);
        }

        // Keep enum autoloading aligned with class parsing: newer syntax may be
        // parseable by php-parser while the current runtime cannot compile it.
        $enumExists = false;
        if ($this->reflectionEnrichmentEnabled() && self::canAutoloadFromPhpNode($node)) {
            try {
                if (\enum_exists($this->name, true)) {
                    $enumExists = true;
                }
            } catch (\Throwable $e) {
                // nothing
            }
        }
        if ($enumExists) {
            $reflectionEnum = Utils::createClassReflectionInstance($this->name);
            $this->readObjectFromReflection($reflectionEnum);
        }

        $this->collectTags($node);

        $this->collectTraitUsesFromPhpNode($node);

        // Extract enum cases from AST
        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof EnumCase) {
                $caseName = $stmt->name->name;
                $case = new PHPEnumCase($this->parserContainer);
                $case->file = $this->file;
                $case = $case->readObjectFromPhpNode($stmt);
                $this->caseDetails[$caseName] = $case;
                $this->cases[$caseName] = $case->value;
            }
        }

        if (!empty($node->implements)) {
            foreach ($node->implements as $interfaceObject) {
                $interfaceFQN = $interfaceObject->toString();
                /** @noinspection PhpSillyAssignmentInspection - hack for phpstan */
                /** @var class-string $interfaceFQN */
                $interfaceFQN = $interfaceFQN;
                $this->interfaces[$interfaceFQN] = $interfaceFQN;
            }
        }

        foreach (self::getLastMethodDeclarations($node) as $methodNameTmp => $method) {
            if (isset($this->methods[$methodNameTmp])) {
                $this->methods[$methodNameTmp] = $this->methods[$methodNameTmp]->readObjectFromPhpNode($method, $this->name);
            } else {
                $this->methods[$methodNameTmp] = (new PHPMethod($this->parserContainer))->readObjectFromPhpNode($method, $this->name);
            }

            if (!$this->methods[$methodNameTmp]->file) {
                $this->methods[$methodNameTmp]->file = $this->file;
            }
        }

        $this->readEarlierMethodDeclarations($node);

        foreach ($node->getConstants() as $constNode) {
            foreach ($constNode->consts as $const) {
                $constNameTmp = $const->name->name;

                if (isset($this->constants[$constNameTmp])) {
                    $this->constants[$constNameTmp] = $this->constants[$constNameTmp]->readObjectFromPhpNode($const);
                } else {
                    $this->constants[$constNameTmp] = (new PHPConst($this->parserContainer))->readObjectFromPhpNode($const);
                }

                if (!$this->constants[$constNameTmp]->file) {
                    $this->constants[$constNameTmp]->file = $this->file;
                }
            }
        }

        return $this;
    }

    /**
     * @param ReflectionClass<object> $clazz
     *
     * @return $this
     */
    public function readObjectFromReflection($clazz): self
    {
        $this->name = $clazz->getName();

        if (!$this->line) {
            $lineTmp = $clazz->getStartLine();
            if ($lineTmp !== false) {
                $this->line = $lineTmp;
            }
        }

        if ($this->endLine === null) {
            $endLineTmp = $clazz->getEndLine();
            if ($endLineTmp !== false) {
                $this->endLine = $endLineTmp;
            }
        }

        $file = $clazz->getFileName();
        if ($file) {
            $this->file = $file;
        }

        // Reflection exposes the same language-level enum guarantees.
        $this->is_final = true;
        $this->is_abstract = false;
        $this->is_anonymous = false;

        $this->collectTraitUsesFromReflection($clazz);

        // Extract PHP 8.0+ attributes
        $this->attributes = Utils::extractAttributesFromReflection($clazz);

        $reflectionEnum = null;
        if ($clazz instanceof ReflectionEnum) {
            $reflectionEnum = $clazz;
        } elseif ($clazz->isEnum()) {
            // Utils::createClassReflectionInstance() intentionally returns a
            // ReflectionClass, even when the reflected class is an enum.
            $enumName = $clazz->getName();
            /** @var class-string<\UnitEnum> $enumName */
            $reflectionEnum = new ReflectionEnum($enumName);
        }

        if ($reflectionEnum !== null) {
            $backingType = $reflectionEnum->getBackingType();
            if ($backingType !== null) {
                $this->scalarType = $backingType->getName();
            }

            foreach ($reflectionEnum->getCases() as $case) {
                $caseName = $case->getName();
                $caseDetail = (new PHPEnumCase($this->parserContainer))->readObjectFromReflection($case);
                $this->caseDetails[$caseName] = $caseDetail;
                $this->cases[$caseName] = $caseDetail->value;
            }
        }

        foreach ($clazz->getInterfaceNames() as $interfaceName) {
            /** @noinspection PhpSillyAssignmentInspection - hack for phpstan */
            /** @var class-string $interfaceName */
            $interfaceName = $interfaceName;
            $this->interfaces[$interfaceName] = $interfaceName;
        }

        foreach ($clazz->getMethods() as $method) {
            $methodNameTmp = $method->getName();

            $this->methods[$methodNameTmp] = (new PHPMethod($this->parserContainer))->readObjectFromReflection($method);

            if (!$this->methods[$methodNameTmp]->file) {
                $this->methods[$methodNameTmp]->file = $this->file;
            }
        }

        foreach ($clazz->getReflectionConstants() as $constant) {
            $constantNameTmp = $constant->getName();

            // ReflectionClassConstant knows whether it represents an enum case.
            // This is authoritative and does not depend on caseDetails having
            // already been populated by a specific reflection implementation.
            if ($constant->isEnumCase()) {
                continue;
            }

            $this->constants[$constantNameTmp] = (new PHPConst($this->parserContainer))->readObjectFromReflection($constant);

            if (!$this->constants[$constantNameTmp]->file) {
                $this->constants[$constantNameTmp]->file = $this->file;
            }
        }

        return $this;
    }
}
