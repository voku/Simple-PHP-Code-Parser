<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Model;

use PhpParser\Comment\Doc;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Param;
use ReflectionParameter;
use voku\SimplePhpParser\Parsers\Helper\DocFactoryProvider;
use voku\SimplePhpParser\Parsers\Helper\Utils;

class PHPParameter extends BasePHPElement
{
    /**
     * @var mixed|null
     */
    public $defaultValue;

    /**
     * Whether the parameter has a default value: $defaultValue is also null if the value is unknown.
     */
    public bool $hasDefaultValue = false;

    /**
     * The default value as it is written in the source, e.g. "SORT_REGULAR | SORT_FLAG_CASE".
     *
     * The value is null without a default value, when the active php-parser lexer does not
     * expose file offsets or when the element was created from reflection.
     */
    public ?string $defaultValueSource = null;

    public ?string $phpDocRaw = null;

    public ?string $type = null;

    public ?string $typeFromDefaultValue = null;

    public ?string $typeFromPhpDoc = null;

    /**
     * Import-aware equivalent of $typeFromPhpDoc for AST-backed models.
     */
    public ?string $typeFromPhpDocResolved = null;

    public ?string $typeFromPhpDocSimple = null;

    public ?string $typeFromPhpDocExtended = null;

    public ?string $typeFromPhpDocMaybeWithComment = null;

    public ?bool $is_vararg = null;

    public ?bool $is_passed_by_ref = null;

    public ?bool $is_promoted = null;

    public ?bool $is_inheritdoc = null;

    /**
     * PHP 8.0+ attributes on this parameter.
     *
     * @var PHPAttribute[]
     */
    public array $attributes = [];

    /**
     * @param Param        $parameter
     * @param FunctionLike $node
     * @param mixed|null   $classStr
     *
     * @return $this
     */
    public function readObjectFromPhpNode($parameter, $node = null, $classStr = null): self
    {
        $parameterVar = $parameter->var;
        if ($parameterVar instanceof \PhpParser\Node\Expr\Error) {
            $this->parseError[] = ($this->line ?? '?') . ':' . ($this->pos ?? '') . ' | may be at this position an expression is required';

            $this->name = \md5(\uniqid('error', true));

            return $this;
        }

        $this->name = \is_string($parameterVar->name) ? $parameterVar->name : '';

        $this->prepareNode($parameter);

        if ($node) {
            $docComment = $node->getDocComment();
            if ($docComment) {
                $docCommentText = $docComment->getText();

                if (\stripos($docCommentText, '@inheritdoc') !== false) {
                    $this->is_inheritdoc = true;
                }

                $this->readPhpDoc($docComment, $this->name, self::getPhpDocContext($node));
            }
        }

        if ($parameter->type !== null) {
            if (!$this->type) {
                $typeStr = Utils::typeNodeToString($parameter->type);
                if ($typeStr !== null) {
                    $this->type = $typeStr;
                }
            }

            if ($parameter->type instanceof \PhpParser\Node\NullableType) {
                if ($this->type && $this->type !== 'null' && \strpos($this->type, 'null|') !== 0) {
                    $this->type = 'null|' . $this->type;
                } elseif (!$this->type) {
                    $this->type = 'null|mixed';
                }
            }
        }

        $this->hasDefaultValue = $parameter->default !== null;
        $this->defaultValueSource = $parameter->getAttribute('defaultValueSource');

        if ($parameter->default) {
            $defaultValue = Utils::getPhpParserValueFromNode($parameter->default, $classStr, $this->parserContainer);
            if ($defaultValue !== Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER) {
                $this->defaultValue = $defaultValue;
                $this->typeFromDefaultValue = self::typeOfValue($parameter->default, $defaultValue);
            }
            // Reflection can have read a value and its type already.
            $this->typeFromDefaultValue ??= self::typeOfValue($parameter->default, $defaultValue);
        }

        $this->is_vararg = $parameter->variadic;

        $this->is_passed_by_ref = $parameter->byRef;

        $this->is_promoted = self::isPromotedParameter($parameter);

        // Extract PHP 8.0+ attributes (only if not already populated by reflection)
        if (empty($this->attributes) && !empty($parameter->attrGroups)) {
            $this->attributes = Utils::extractAttributesFromAstNode($parameter->attrGroups, $this->parserContainer);
        }

        return $this;
    }

    /**
     * @param ReflectionParameter $parameter
     *
     * @return $this
     */
    public function readObjectFromReflection($parameter): self
    {
        $this->name = $parameter->getName();

        $method = $parameter->getDeclaringFunction();
        if (!$this->line) {
            $lineTmp = $method->getStartLine();
            if ($lineTmp !== false) {
                $this->line = $lineTmp;
            }
        }

        $fileTmp = $method->getFileName();
        if ($fileTmp !== false) {
            $this->file = $fileTmp;
        }

        $this->hasDefaultValue = $parameter->isDefaultValueAvailable();
        if ($this->hasDefaultValue) {
            try {
                $this->defaultValue = $parameter->getDefaultValue();
            } catch (\ReflectionException $e) {
                // nothing
            // PHPStan's stub only declares \ReflectionException for
            // getDefaultValue(), but it also throws \Error at runtime
            // when the default references a private/protected constant
            // reflected from outside its declaring class scope.
            // @phpstan-ignore catch.neverThrown
            } catch (\Error $e) {
            }
            if ($this->defaultValue !== null) {
                $this->typeFromDefaultValue = Utils::normalizePhpType(\gettype($this->defaultValue));
            }
        }

        $docComment = $method->getDocComment();
        if ($docComment) {
            if (\stripos($docComment, '@inheritdoc') !== false) {
                $this->is_inheritdoc = true;
            }

            $this->readPhpDoc($docComment, $this->name);
        }

        try {
            $type = $parameter->getType();
        } catch (\ReflectionException $e) {
            $type = null;
        }
        if ($type !== null) {
            $this->type = self::reflectionTypeToString($type);

            try {
                $constNameTmp = $parameter->getDefaultValueConstantName();
                if ($constNameTmp && \defined($constNameTmp)) {
                    $defaultTmp = \constant($constNameTmp);
                    if ($defaultTmp === null) {
                        if ($this->type && $this->type !== 'null' && \strpos($this->type, 'null|') !== 0) {
                            $this->type = 'null|' . $this->type;
                        } elseif (!$this->type) {
                            $this->type = 'null|mixed';
                        }
                    }
                }
            } catch (\ReflectionException | \Error $e) {
                // \Error (not \ReflectionException) is what constant()/
                // getDefaultValueConstantName() throw when the default
                // references a private/protected constant reflected from
                // outside its declaring class scope.
                if ($type->allowsNull()) {
                    if ($this->type && $this->type !== 'null' && \strpos($this->type, 'null|') !== 0) {
                        $this->type = 'null|' . $this->type;
                    } elseif (!$this->type) {
                        $this->type = 'null|mixed';
                    }
                }
            }
        }

        $this->is_vararg = $parameter->isVariadic();

        $this->is_passed_by_ref = $parameter->isPassedByReference();

        if (\method_exists($parameter, 'isPromoted')) {
            $this->is_promoted = $parameter->isPromoted();
        }

        // Extract PHP 8.0+ attributes
        $this->attributes = Utils::extractAttributesFromReflection($parameter);

        return $this;
    }

    /**
     * @return string|null
     */
    public function getType(): ?string
    {
        if ($this->typeFromPhpDocExtended) {
            return $this->typeFromPhpDocExtended;
        }

        if ($this->type) {
            return $this->type;
        }

        if ($this->typeFromPhpDocSimple) {
            return $this->typeFromPhpDocSimple;
        }

        return null;
    }

    /**
     * @param Doc|string $doc
     */
    private function readPhpDoc($doc, string $parameterName, ?\phpDocumentor\Reflection\Types\Context $context = null): void
    {
        if ($doc instanceof Doc) {
            $docComment = $doc->getText();
        } else {
            $docComment = $doc;
        }
        if ($docComment === '') {
            return;
        }

        try {
            $phpDoc = DocFactoryProvider::getDocFactory()->create($docComment);

            $parsedParamTags = $phpDoc->getTagsByName('param');

            if (!empty($parsedParamTags)) {
                foreach ($parsedParamTags as $parsedParamTag) {
                    // check only the current "param"-tag
                    if (
                        $parsedParamTag instanceof \phpDocumentor\Reflection\DocBlock\Tags\Param
                        &&
                        \strtoupper($parameterName) !== \strtoupper((string) $parsedParamTag->getVariableName())
                    ) {
                        continue;
                    }

                    $parsedParamTagParam = Utils::removeLinePrefixInQuotes((string) $parsedParamTag);

                    if ($parsedParamTag instanceof \phpDocumentor\Reflection\DocBlock\Tags\Param) {
                        $type = $parsedParamTag->getType();
                        $this->typeFromPhpDoc = Utils::normalizePhpType($type . '');

                        $typeFromPhpDocMaybeWithCommentTmp = \trim($parsedParamTagParam);
                        if (
                            $typeFromPhpDocMaybeWithCommentTmp
                            &&
                            \strpos($typeFromPhpDocMaybeWithCommentTmp, '$') !== 0
                        ) {
                            $this->typeFromPhpDocMaybeWithComment = $typeFromPhpDocMaybeWithCommentTmp;
                        }

                        $typeTmp = Utils::parseDocTypeObject($type);
                        if ($typeTmp !== '') {
                            $this->typeFromPhpDocSimple = $typeTmp;
                        }
                    }

                    $spitedData = Utils::splitTypeAndVariable($parsedParamTag);
                    $variableName = $spitedData['variableName'];

                    // check only the current "param"-tag
                    if ($variableName && \strtoupper($parameterName) === \strtoupper($variableName)) {
                        $this->phpDocRaw = $parsedParamTagParam;
                        $this->typeFromPhpDocExtended = Utils::modernPhpdoc($parsedParamTagParam);
                    }

                    break;
                }
            }

            $parsedParamTags = \array_merge(
                $phpDoc->getTagsByName('psalm-param'),
                $phpDoc->getTagsByName('phpstan-param')
            );

            if (!empty($parsedParamTags)) {
                foreach ($parsedParamTags as $parsedParamTag) {
                    if (!$parsedParamTag instanceof \phpDocumentor\Reflection\DocBlock\Tags\Generic) {
                        continue;
                    }

                    $spitedData = Utils::splitTypeAndVariable($parsedParamTag);
                    $parsedParamTagStr = $spitedData['parsedParamTagStr'];
                    $variableName = $spitedData['variableName'];

                    // check only the current "param"-tag
                    if (!$variableName || \strtoupper($parameterName) !== \strtoupper($variableName)) {
                        continue;
                    }

                    $this->typeFromPhpDocExtended = Utils::modernPhpdoc($parsedParamTagStr);
                }
            }
        } catch (\Exception $e) {
            $this->addParseError($e);
        }

        try {
            $resolvedPhpDoc = DocFactoryProvider::getDocFactory()->create($docComment, $context);
            foreach ($resolvedPhpDoc->getTagsByName('param') as $resolvedParamTag) {
                if (
                    $resolvedParamTag instanceof \phpDocumentor\Reflection\DocBlock\Tags\Param
                    && \strtoupper($parameterName) === \strtoupper((string)$resolvedParamTag->getVariableName())
                ) {
                    $this->typeFromPhpDocResolved = (string)$resolvedParamTag->getType();

                    break;
                }
            }
        } catch (\Exception $e) {
            $this->addParseError($e);
        }

        try {
            $this->readPhpDocByTokens($docComment, $parameterName);
        } catch (\Exception $e) {
            $this->addParseError($e);
        }

        $this->reportBrokenParamTagWithoutType($docComment, $parameterName);
    }

    /**
     * @throws \PHPStan\PhpDocParser\Parser\ParserException
     */
    private function readPhpDocByTokens(string $docComment, string $parameterName): void
    {
        $paramContents = Utils::phpdocParamContents($docComment);
        $paramContent = $paramContents['standard'][$parameterName] ?? null;
        $extendedParamContent = $paramContents['extended'][$parameterName] ?? null;

        // Prefer @phpstan-param / @psalm-param over plain @param regardless of tag order.
        $bestContent = null;
        if ($extendedParamContent !== null && $extendedParamContent !== '') {
            $bestContent = $extendedParamContent;
        } elseif ($paramContent !== null && $paramContent !== '') {
            $bestContent = $paramContent;
        }

        if ($bestContent) {
            if (!$this->phpDocRaw) {
                $this->phpDocRaw = $bestContent . ' ' . '$' . $parameterName;
            }
            try {
                $this->typeFromPhpDocExtended = Utils::modernPhpdoc($bestContent);
            } catch (\PHPStan\PhpDocParser\Parser\ParserException $e) {
                $recoveredType = Utils::recoverBrokenPhpdocType($bestContent);
                if ($recoveredType !== null) {
                    $normalizedRecoveredType = Utils::normalizePhpType($recoveredType);
                    $this->typeFromPhpDoc = $this->typeFromPhpDoc ?? $normalizedRecoveredType;
                    $this->typeFromPhpDocSimple = $this->typeFromPhpDocSimple ?? $normalizedRecoveredType;
                    $this->typeFromPhpDocExtended = $recoveredType;
                }

                $this->addParseError($e);
            }
        }
    }

    private function reportBrokenParamTagWithoutType(string $docComment, string $parameterName): void
    {
        if ($this->line === null) {
            return;
        }

        // Building the exact pattern for every parameter is expensive and almost never needed.
        if (!\preg_match('#@(?:psalm-|phpstan-)?param[ \t]+\$#', $docComment)) {
            return;
        }

        if (!\preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/u', $parameterName)) {
            return;
        }

        if (
            !\preg_match(
                '#@(param|psalm-param|phpstan-param)[ \t]+\$' . $parameterName . '(?=[ \t\r\n\*]|$)#u',
                $docComment
            )
        ) {
            return;
        }

        try {
            // Re-parse the malformed tag payload to preserve the original parser
            // error message even though the docblock library now falls back to mixed.
            Utils::modernPhpdoc('$' . $parameterName);
        } catch (\Exception $e) {
            $this->addParseError($e);
        }
    }

    private function addParseError(\Exception $e): void
    {
        $tmpErrorMessage = $this->name . ':' . ($this->line ?? '?') . ' | ' . \print_r($e->getMessage(), true);
        $this->parseError[\md5($tmpErrorMessage)] = $tmpErrorMessage;
    }
}
