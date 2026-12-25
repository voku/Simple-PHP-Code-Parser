<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Model;

use PhpParser\Comment\Doc;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Property;
use ReflectionProperty;
use voku\SimplePhpParser\Parsers\Helper\DocFactoryProvider;
use voku\SimplePhpParser\Parsers\Helper\Utils;

class PHPProperty extends BasePHPElement
{
    /**
     * @var mixed|null
     */
    public $defaultValue;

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

    /**
     * @phpstan-var ''|'private'|'protected'|'public'
     */
    public string $access = '';

    public ?bool $is_static = null;

    public ?bool $is_readonly = null;

    public ?bool $is_inheritdoc = null;

    /**
     * PHP 8.4+ asymmetric visibility: the set-visibility when different from
     * the main (get) visibility. One of 'public', 'protected', 'private', or ''.
     *
     * @phpstan-var ''|'private'|'protected'|'public'
     */
    public string $access_set = '';

    public ?bool $is_abstract = null;

    public ?bool $is_final = null;

    /**
     * PHP 8.4+ property hooks defined on this property.
     * Keyed by hook name ('get', 'set').
     *
     * @var array<string, array{name: string, is_final: bool, params: list<string>}>
     */
    public array $hooks = [];

    /**
     * PHP 8.0+ attributes on this property.
     *
     * @var PHPAttribute[]
     */
    public array $attributes = [];

    /**
     * @param Property                                        $node
     * @param string|null                                     $classStr
     * @param \PhpParser\Node\PropertyItem|\PhpParser\Node\Stmt\PropertyProperty|null $propertyItem
     *
     * @phpstan-param class-string|null $classStr
     *
     * @return $this
     */
    public function readObjectFromPhpNode($node, $classStr = null, ?object $propertyItem = null): self
    {
        $propertyItem ??= $node->props[0];

        $this->name = $this->getConstantFQN($node, $propertyItem->name->name);

        $this->is_static = $node->isStatic();

        // Keep the guard for cross-version php-parser compatibility when readonly
        // helpers are restored or backported differently in downstream installs.
        if (\method_exists($node, 'isReadonly')) {
            $this->is_readonly = $node->isReadonly();
        }

        // PHP 8.4+ abstract / final properties
        if (\method_exists($node, 'isAbstract')) {
            $this->is_abstract = $node->isAbstract();
        }
        if (\method_exists($node, 'isFinal')) {
            $this->is_final = $node->isFinal();
        }

        // PHP 8.4+ asymmetric visibility
        $this->access_set = self::getAsymmetricSetVisibility($node);

        // PHP 8.4+ property hooks
        if (!empty($node->hooks)) {
            $this->hooks = $this->extractHooksFromPhpParserNodes($node->hooks);
        }

        // Extract PHP 8.0+ attributes (only if not already populated by reflection)
        if (empty($this->attributes) && !empty($node->attrGroups)) {
            $this->attributes = Utils::extractAttributesFromAstNode($node->attrGroups, $this->parserContainer);
        }

        $this->prepareNode($node);
        if (\count($node->props) !== 1) {
            // `public $a, $b;` has no declaration that one property owns exclusively.
            $this->prepareSourceRange(null);
        }

        $docComment = $node->getDocComment();
        if ($docComment) {
            $docCommentText = $docComment->getText();

            if (\stripos($docCommentText, '@inheritdoc') !== false) {
                $this->is_inheritdoc = true;
            }

            $this->readPhpDoc($docComment, self::getPhpDocContext($node));
        }

        if ($node->type !== null) {
            if (!$this->type) {
                $typeStr = Utils::typeNodeToString($node->type);
                if ($typeStr !== null) {
                    $this->type = $typeStr;
                }
            }

            if ($node->type instanceof \PhpParser\Node\NullableType) {
                $this->type = self::normalizeNullableTypeString($this->type);
            }
        }

        if ($propertyItem->default !== null) {
            $defaultValue = Utils::getPhpParserValueFromNode($propertyItem->default, $classStr, $this->parserContainer);
            if ($defaultValue !== Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER) {
                $this->defaultValue = $defaultValue;
                $this->typeFromDefaultValue = self::typeOfValue($propertyItem->default, $defaultValue);
            }
            // Reflection can have read a value and its type already.
            $this->typeFromDefaultValue ??= self::typeOfValue($propertyItem->default, $defaultValue);
        }

        if ($node->isPrivate()) {
            $this->access = 'private';
        } elseif ($node->isProtected()) {
            $this->access = 'protected';
        } else {
            $this->access = 'public';
        }

        return $this;
    }

    /**
     * @param Param        $parameter
     * @param string|null  $classStr
     *
     * @phpstan-param class-string|null $classStr
     *
     * @return $this
     */
    public function readObjectFromPromotedParam(Param $parameter, ?string $classStr = null): self
    {
        $parameterVar = $parameter->var;
        if (!($parameterVar instanceof \PhpParser\Node\Expr\Variable)) {
            return $this;
        }

        $parameterName = $parameterVar->name;
        if (!\is_string($parameterName)) {
            return $this;
        }

        $this->prepareNode($parameter);

        $this->name = $parameterName;
        $this->is_static = false;

        $this->access = self::getVisibilityFromModifierFlags($parameter->flags);
        if ($this->access === '') {
            $this->access = 'public';
        }

        $this->is_readonly = self::hasReadonlyModifier($parameter->flags);
        $this->is_final = self::hasFinalModifier($parameter->flags);
        $this->access_set = self::getAsymmetricSetVisibility($parameter);

        if (!empty($parameter->hooks)) {
            $this->hooks = $this->extractHooksFromPhpParserNodes($parameter->hooks);
        }

        if ($parameter->type !== null) {
            $typeStr = Utils::typeNodeToString($parameter->type);
            if ($typeStr !== null) {
                $this->type = $typeStr;
            }

            if ($parameter->type instanceof \PhpParser\Node\NullableType) {
                $this->type = self::normalizeNullableTypeString($this->type);
            }
        }

        if ($parameter->default !== null) {
            $defaultValue = Utils::getPhpParserValueFromNode($parameter->default, $classStr, $this->parserContainer);
            if ($defaultValue !== Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER) {
                $this->defaultValue = $defaultValue;
                $this->typeFromDefaultValue = self::typeOfValue($parameter->default, $defaultValue);
            }
            // Reflection can have read a value and its type already.
            $this->typeFromDefaultValue ??= self::typeOfValue($parameter->default, $defaultValue);
        }

        if (!empty($parameter->attrGroups)) {
            $this->attributes = Utils::extractAttributesFromAstNode($parameter->attrGroups, $this->parserContainer);
        }

        return $this;
    }
    /**
     * @param ReflectionProperty $property
     *
     * @return $this
     */
    public function readObjectFromReflection($property): self
    {
        $this->name = $property->getName();

        $file = $property->getDeclaringClass()->getFileName();
        if ($file) {
            $this->file = $file;
        }

        $this->is_static = $property->isStatic();

        // Extract PHP 8.0+ attributes
        $this->attributes = Utils::extractAttributesFromReflection($property);

        if ($this->is_static) {
            try {
                if (\class_exists($property->getDeclaringClass()->getName(), true)) {
                    $this->defaultValue = $property->getValue();
                }
            } catch (\Exception $e) {
                // nothing
            }

            if ($this->defaultValue !== null) {
                $this->typeFromDefaultValue = Utils::normalizePhpType(\gettype($this->defaultValue));
            }
        }

        if (method_exists($property, 'isReadOnly')) {
            $this->is_readonly = $property->isReadOnly();
        }

        // PHP 8.4+ abstract / final properties (via reflection)
        if (\method_exists($property, 'isAbstract')) {
            $this->is_abstract = $property->isAbstract();
        }
        if (\method_exists($property, 'isFinal')) {
            $this->is_final = $property->isFinal();
        }

        // PHP 8.4+ asymmetric visibility (via reflection)
        $this->access_set = self::getAsymmetricSetVisibility($property);

        // PHP 8.4+ property hooks (via reflection)
        if (\method_exists($property, 'getHooks')) {
            $this->hooks = $this->extractHooksFromReflection($property->getHooks());
        }

        $docComment = $property->getDocComment();
        if ($docComment) {
            if (\stripos($docComment, '@inheritdoc') !== false) {
                $this->is_inheritdoc = true;
            }

            $this->readPhpDoc($docComment);
        }

        if (\method_exists($property, 'getType')) {
            $type = $property->getType();
            if ($type !== null) {
                $this->type = self::reflectionTypeToString($type);

                if ($type->allowsNull()) {
                    $this->type = self::normalizeNullableTypeString($this->type);
                }
            }
        }

        if ($property->isProtected()) {
            $access = 'protected';
        } elseif ($property->isPrivate()) {
            $access = 'private';
        } else {
            $access = 'public';
        }
        $this->access = $access;

        return $this;
    }

    /**
     * @param array<int, object> $hooks
     *
     * @return array<string, array{name: string, is_final: bool, params: list<string>}>
     */
    private function extractHooksFromPhpParserNodes(array $hooks): array
    {
        $parsedHooks = [];

        foreach ($hooks as $hook) {
            $hookNameNode = $hook->name ?? null;
            if (!$hookNameNode instanceof \PhpParser\Node\Identifier) {
                continue;
            }

            $hookName = $hookNameNode->toString();
            $hookParams = [];

            foreach ($hook->params ?? [] as $param) {
                if (!isset($param->var) || $param->var instanceof \PhpParser\Node\Expr\Error) {
                    continue;
                }

                $paramName = \is_string($param->var->name ?? null) ? $param->var->name : '';
                if ($paramName === '') {
                    continue;
                }

                $paramStr = '';
                if (($param->type ?? null) !== null) {
                    $typeStr = Utils::typeNodeToString($param->type);
                    if ($typeStr !== null) {
                        $paramStr .= $typeStr . ' ';
                    }
                }

                $paramStr .= '$' . $paramName;
                $hookParams[] = $paramStr;
            }

            $parsedHooks[$hookName] = [
                'name'     => $hookName,
                'is_final' => \method_exists($hook, 'isFinal') ? $hook->isFinal() : false,
                'params'   => $hookParams,
            ];
        }

        return $parsedHooks;
    }

    /**
     * @param array<array-key, object> $hooks
     *
     * @return array<string, array{name: string, is_final: bool, params: list<string>}>
     */
    private function extractHooksFromReflection(array $hooks): array
    {
        $parsedHooks = [];

        foreach ($hooks as $hook) {
            if (!\method_exists($hook, 'getName') || !\method_exists($hook, 'getParameters')) {
                continue;
            }

            $hookName = $hook->getName();
            $hookParams = [];

            foreach ($hook->getParameters() as $param) {
                $paramStr = '';
                $paramType = $param->getType();
                if ($paramType !== null) {
                    $paramStr .= $paramType . ' ';
                }
                $paramStr .= '$' . $param->getName();
                $hookParams[] = $paramStr;
            }

            $parsedHooks[$hookName] = [
                'name'     => $hookName,
                'is_final' => \method_exists($hook, 'isFinal') ? $hook->isFinal() : false,
                'params'   => $hookParams,
            ];
        }

        return $parsedHooks;
    }

    private static function normalizeNullableTypeString(?string $type): string
    {
        if ($type === null || $type === '') {
            return 'null|mixed';
        }

        if ($type === 'null') {
            return 'null|mixed';
        }

        $typeParts = \explode('|', $type);
        if (\in_array('null', $typeParts, true)) {
            return $type;
        }

        \array_unshift($typeParts, 'null');

        return \implode('|', $typeParts);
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
    private function readPhpDoc($doc, ?\phpDocumentor\Reflection\Types\Context $context = null): void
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

            $parsedParamTags = $phpDoc->getTagsByName('var');

            if (!empty($parsedParamTags)) {
                foreach ($parsedParamTags as $parsedParamTag) {
                    $parsedParamTagParam = Utils::removeLinePrefixInQuotes((string) $parsedParamTag);

                    if ($parsedParamTag instanceof \phpDocumentor\Reflection\DocBlock\Tags\Var_) {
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

                    $this->phpDocRaw = $parsedParamTagParam;
                    $this->typeFromPhpDocExtended = Utils::modernPhpdoc($parsedParamTagParam);
                }
            }

            $parsedParamTags = $phpDoc->getTagsByName('psalm-var')
                               + $phpDoc->getTagsByName('phpstan-var');

            if (!empty($parsedParamTags)) {
                foreach ($parsedParamTags as $parsedParamTag) {
                    if (!$parsedParamTag instanceof \phpDocumentor\Reflection\DocBlock\Tags\Generic) {
                        continue;
                    }

                    $spitedData = Utils::splitTypeAndVariable($parsedParamTag);
                    $parsedParamTagStr = $spitedData['parsedParamTagStr'];

                    $this->typeFromPhpDocExtended = Utils::modernPhpdoc($parsedParamTagStr);
                }
            }
        } catch (\Exception $e) {
            $tmpErrorMessage = $this->name . ':' . ($this->line ?? '?') . ' | ' . \print_r($e->getMessage(), true);
            $this->parseError[\md5($tmpErrorMessage)] = $tmpErrorMessage;
        }

        try {
            $resolvedPhpDoc = DocFactoryProvider::getDocFactory()->create($docComment, $context);
            $resolvedVarTags = $resolvedPhpDoc->getTagsByName('var');
            if (isset($resolvedVarTags[0]) && $resolvedVarTags[0] instanceof \phpDocumentor\Reflection\DocBlock\Tags\Var_) {
                $this->typeFromPhpDocResolved = (string)$resolvedVarTags[0]->getType();
            }
        } catch (\Exception $e) {
            $tmpErrorMessage = $this->name . ':' . ($this->line ?? '?') . ' | ' . \print_r($e->getMessage(), true);
            $this->parseError[\md5($tmpErrorMessage)] = $tmpErrorMessage;
        }

        try {
            $this->readPhpDocByTokens($docComment);
        } catch (\Exception $e) {
            $tmpErrorMessage = $this->name . ':' . ($this->line ?? '?') . ' | ' . \print_r($e->getMessage(), true);
            $this->parseError[\md5($tmpErrorMessage)] = $tmpErrorMessage;
        }
    }

    /**
     * @throws \PHPStan\PhpDocParser\Parser\ParserException
     */
    private function readPhpDocByTokens(string $docComment): void
    {
        if (!\str_contains($docComment, '@var') && !\str_contains($docComment, '-var')) {
            return;
        }

        $tokens = Utils::modernPhpdocTokens($docComment);

        // Track standard (@var) and extended (@phpstan-var / @psalm-var) content separately
        // so that the more specific phpstan/psalm annotation always wins regardless of tag order.
        $varContent = null;
        $extendedVarContent = null;
        $currentTarget = null; // 'standard' | 'extended'

        foreach ($tokens->getTokens() as $token) {
            $content = $token[0];

            if ($content === '@var') {
                $currentTarget = 'standard';
                $varContent = '';
                continue;
            }

            if ($content === '@psalm-var' || $content === '@phpstan-var') {
                $currentTarget = 'extended';
                $extendedVarContent = '';
                continue;
            }

            if ($currentTarget === 'standard') {
                $varContent .= $content;
            } elseif ($currentTarget === 'extended') {
                $extendedVarContent .= $content;
            }
        }

        // Prefer @phpstan-var / @psalm-var over plain @var regardless of tag order.
        $bestContent = null;
        if ($extendedVarContent !== null && \trim($extendedVarContent) !== '') {
            $bestContent = \trim($extendedVarContent);
        } elseif ($varContent !== null && \trim($varContent) !== '') {
            $bestContent = \trim($varContent);
        }

        if ($bestContent) {
            if (!$this->phpDocRaw) {
                $this->phpDocRaw = $bestContent;
            }
                $this->typeFromPhpDocExtended = Utils::modernPhpdoc($bestContent);
        }
    }
}
