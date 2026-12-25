<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Model;

use voku\SimplePhpParser\Parsers\Helper\DocFactoryProvider;
use voku\SimplePhpParser\Parsers\Helper\Utils;

class PHPMethod extends PHPFunction
{
    /**
     * @phpstan-var ''|'private'|'protected'|'public'
     */
    public string $access = '';

    public ?bool $is_static = null;

    public ?bool $is_final = null;

    public ?bool $is_abstract = null;

    public ?bool $is_inheritdoc = null;

    /**
     * Whether the method has the #[\Override] attribute.
     */
    public ?bool $is_override = null;

    /**
     * @phpstan-var null|class-string
     */
    public ?string $parentName = null;

    /**
     * @param \PhpParser\Node $node
     * @param string|null     $classStr
     *
     * @phpstan-param null|class-string $classStr
     *
     * @return $this
     */
    public function readObjectFromPhpNode($node, $classStr = null): PHPFunction
    {
        \assert($node instanceof \PhpParser\Node\Stmt\ClassMethod);

        $this->prepareNode($node);

        $this->parentName = static::getFQN($node->getAttribute('parent'));

        $this->name = $node->name->name;

        $this->is_returned_by_ref = $node->byRef;

        $docComment = $node->getDocComment();
        if ($docComment) {
            try {
                $phpDoc = DocFactoryProvider::getDocFactory()->create($docComment->getText(), self::getPhpDocContext($node));
                $this->summary = $phpDoc->getSummary();
                $this->description = (string) $phpDoc->getDescription();
            } catch (\Exception $e) {
                $tmpErrorMessage = \sprintf(
                    '%s->%s:%s | %s',
                    $this->parentName,
                    $this->name,
                    $this->line ?? '?',
                    \print_r($e->getMessage(), true)
                );
                $this->parseError[\md5($tmpErrorMessage)] = $tmpErrorMessage;
            }
        }

        if ($node->returnType) {
            if (!$this->returnType) {
                $returnTypeStr = Utils::typeNodeToString($node->returnType);
                if ($returnTypeStr !== null) {
                    $this->returnType = $returnTypeStr;
                }
            }

            if ($node->returnType instanceof \PhpParser\Node\NullableType) {
                if ($this->returnType && $this->returnType !== 'null' && \strpos($this->returnType, 'null|') !== 0) {
                    $this->returnType = 'null|' . $this->returnType;
                } elseif (!$this->returnType) {
                    $this->returnType = 'null|mixed';
                }
            }
        }

        $this->collectTags($node);

        $docComment = $node->getDocComment();
        if ($docComment) {
            $docCommentText = $docComment->getText();

            if (\stripos($docCommentText, '@inheritdoc') !== false) {
                $this->is_inheritdoc = true;
            }

            $this->readPhpDoc($docComment, self::getPhpDocContext($node));
        }

        $this->is_final = $node->isFinal();

        $this->is_abstract = $node->isAbstract();

        $this->is_static = $node->isStatic();

        // Extract PHP 8.0+ attributes (only if not already populated by reflection)
        if (empty($this->attributes) && !empty($node->attrGroups)) {
            $this->attributes = Utils::extractAttributesFromAstNode($node->attrGroups, $this->parserContainer);
        }

        // Detect #[\Override] (PHP 8.3+)
        if ($this->is_override === null) {
            foreach ($this->attributes as $attr) {
                if ($attr->name === 'Override') {
                    $this->is_override = true;

                    break;
                }
            }
        }

        if ($node->isPrivate()) {
            $this->access = 'private';
        } elseif ($node->isProtected()) {
            $this->access = 'protected';
        } else {
            $this->access = 'public';
        }

        foreach ($node->getParams() as $parameter) {
            $parameterVar = $parameter->var;
            if ($parameterVar instanceof \PhpParser\Node\Expr\Error) {
                $this->parseError[] = \sprintf(
                    '%s:%s | maybe at this position an expression is required',
                    $this->line ?? '?',
                    $this->pos ?? ''
                );

                return $this;
            }

            $parameterNameTmp = $parameterVar->name;
            \assert(\is_string($parameterNameTmp));

            if (isset($this->parameters[$parameterNameTmp])) {
                $this->parameters[$parameterNameTmp] = $this->parameters[$parameterNameTmp]->readObjectFromPhpNode($parameter, $node, $classStr);
            } else {
                $this->parameters[$parameterNameTmp] = (new PHPParameter($this->parserContainer))->readObjectFromPhpNode($parameter, $node, $classStr);
            }
        }

        return $this;
    }

    /**
     * @param \ReflectionFunctionAbstract $method
     *
     * @return $this
     */
    public function readObjectFromReflection($method): PHPFunction
    {
        \assert($method instanceof \ReflectionMethod);

        $this->name = $method->getName();

        $this->is_returned_by_ref = $method->returnsReference();

        if (!$this->line) {
            $lineTmp = $method->getStartLine();
            if ($lineTmp !== false) {
                $this->line = $lineTmp;
            }
        }

        if ($this->endLine === null) {
            $endLineTmp = $method->getEndLine();
            if ($endLineTmp !== false) {
                $this->endLine = $endLineTmp;
            }
        }

        $file = $method->getFileName();
        if ($file) {
            $this->file = $file;
        }

        $this->is_static = $method->isStatic();

        $this->is_final = $method->isFinal();

        $this->is_abstract = $method->isAbstract();

        // Extract PHP 8.0+ attributes
        $this->attributes = Utils::extractAttributesFromReflection($method);

        // Detect #[\Override] (PHP 8.3+)
        foreach ($this->attributes as $attr) {
            if ($attr->name === 'Override') {
                $this->is_override = true;

                break;
            }
        }

        $returnType = $method->getReturnType();
        if ($returnType !== null) {
            if ($returnType instanceof \ReflectionNamedType) {
                $this->returnType = $returnType->getName();
            } else {
                $this->returnType = $returnType . '';
            }

            if ($returnType->allowsNull()) {
                if ($this->returnType && $this->returnType !== 'null' && \strpos($this->returnType, 'null|') !== 0) {
                    $this->returnType = 'null|' . $this->returnType;
                } elseif (!$this->returnType) {
                    $this->returnType = 'null|mixed';
                }
            }
        }

        $this->readDocBlockFromReflection($method);

        $docComment = $method->getDocComment();
        if ($docComment) {
            if (\stripos($docComment, '@inheritdoc') !== false) {
                $this->is_inheritdoc = true;
            }

            $this->readPhpDoc($docComment);
        }

        if (!$this->returnTypeFromPhpDoc) {
            try {
                $phpDoc = DocFactoryProvider::getDocFactory()->create((string)$method->getDocComment());
                $returnTypeTmp = $phpDoc->getTagsByName('return');
                if (
                    \count($returnTypeTmp) === 1
                    &&
                    $returnTypeTmp[0] instanceof \phpDocumentor\Reflection\DocBlock\Tags\Return_
                ) {
                    $this->returnTypeFromPhpDoc = Utils::parseDocTypeObject($returnTypeTmp[0]->getType());
                }
            } catch (\Exception $e) {
                // ignore
            }
        }

        if ($method->isProtected()) {
            $access = 'protected';
        } elseif ($method->isPrivate()) {
            $access = 'private';
        } else {
            $access = 'public';
        }
        $this->access = $access;

        foreach ($method->getParameters() as $parameter) {
            $param = (new PHPParameter($this->parserContainer))->readObjectFromReflection($parameter);
            $this->parameters[$param->name] = $param;
        }

        return $this;
    }
}
