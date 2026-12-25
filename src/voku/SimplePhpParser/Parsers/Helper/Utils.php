<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Helper;

use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Error;
use PhpParser\Node\Arg;
use PhpParser\Node\Const_;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\PrettyPrinter\Standard;
use RecursiveArrayIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionFunction;
use voku\SimplePhpParser\Model\PHPAttribute;
use voku\SimplePhpParser\Model\PHPAttributeExpression;

final class Utils
{
    public const GET_PHP_PARSER_VALUE_FROM_NODE_HELPER = '!!!_SIMPLE_PHP_CODE_PARSER_HELPER_!!!';

    /**
     * The tags reflection-docblock parses with phpstan/phpdoc-parser, see removeLinePrefixInQuotes().
     *
     * @internal
     */
    public const TAGS_WITH_LINE_PREFIX = [
        'param',
        'var',
        'return',
        'property',
        'property-read',
        'property-write',
        'method',
        'mixin',
        'extends',
        'implements',
        'template',
        'template-covariant',
        'template-extends',
        'template-implements',
        'throws',
    ];

    private const MAX_BROKEN_PHPDOC_RECOVERY_ATTEMPTS = 32;
    private const MAX_PHPDOC_TYPE_CACHE_ENTRIES = 2048;

    /**
     * @param array<mixed> $arr
     * @param bool  $group
     *
     * @return array<int|string, mixed>
     */
    public static function flattenArray(array $arr, bool $group): array
    {
        return \iterator_to_array(new RecursiveIteratorIterator(new RecursiveArrayIterator($arr)), $group);
    }

    /**
     * Remove the "* " that reflection-docblock >= 6.0.2 leaves in a tag.
     *
     * It puts "* " in front of every continuation line for the lexer of phpstan/phpdoc-parser
     * and removes it again afterwards, but not from double-quoted text with a line break,
     * because that is a single token.
     */
    public static function removeLinePrefixInQuotes(string $tagText): string
    {
        static $isPrefixLeft = null;

        if (!\str_contains($tagText, "\n* ")) {
            return $tagText;
        }

        // Other versions keep the text as it is, where "* " can only be a list.
        $isPrefixLeft ??= \str_contains(
            (string) DocFactoryProvider::getDocFactory()->create("/**\n * @var string \"a\n * b\"\n */")->getTags()[0],
            '*'
        );
        if (!$isPrefixLeft) {
            return $tagText;
        }

        // Skip the quoted strings within one line, as the lexer does.
        return (string) \preg_replace_callback(
            '~(?:\'(?:\\\\[^\r\n]|[^\'\r\n\\\\])*+\'|"(?:\\\\[^\r\n]|[^"\r\n\\\\])*+")(*SKIP)(*FAIL)|"[^"]*+"~',
            static fn (array $match): string => \str_replace("\n* ", "\n", $match[0]),
            $tagText
        );
    }

    /**
     * @param \phpDocumentor\Reflection\DocBlock\Tag $parsedParamTag
     *
     * @return array{parsedParamTagStr: string, variableName: null|string}
     */
    public static function splitTypeAndVariable(\phpDocumentor\Reflection\DocBlock\Tag $parsedParamTag): array
    {
        $parsedParamTagStr = $parsedParamTag . '';
        $variableName = null;

        if (\strpos($parsedParamTagStr, '$') !== false) {
            \preg_match('#\$(?<variableName>[^ ]*)#u', $parsedParamTagStr, $variableNameHelper);
            if (isset($variableNameHelper['variableName'])) {
                $variableName = $variableNameHelper['variableName'];
            }
            $parsedParamTagStr = \str_replace(
                '$' . (string) $variableName,
                '',
                $parsedParamTagStr
            );
        }

        // clean-up
        if ($variableName) {
            $variableName = \str_replace('$', '', $variableName);
        }

        $parsedParamTagStr = \trim($parsedParamTagStr);

        return [
            'parsedParamTagStr' => $parsedParamTagStr,
            'variableName'      => $variableName,
        ];
    }

    /**
     * @param \PhpParser\Node\Arg|\PhpParser\Node\Const_|\PhpParser\Node\Expr $node
     * @param string|null                                                     $classStr
     * @param \voku\SimplePhpParser\Parsers\Helper\ParserContainer|null       $parserContainer
     *
     * @phpstan-param class-string|null                                         $classStr
     *
     * @return mixed
     *               Will return "Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER" if we can't get the default value
     */
    public static function getPhpParserValueFromNode(
        $node,
        ?string $classStr = null,
        ?ParserContainer $parserContainer = null
    ) {
        if ($node instanceof Arg || $node instanceof Const_) {
            return self::getPhpParserValueFromNode($node->value, $classStr, $parserContainer);
        }

        if ($node instanceof Scalar && \property_exists($node, 'value')) {
            return $node->value;
        }

        if ($node instanceof Array_) {
            return self::getArrayValueFromNode($node, $classStr, $parserContainer);
        }

        if ($node instanceof \PhpParser\Node\Expr\ClassConstFetch) {
            // `(FOO)::BAR` and `Foo::{$name}` parse fine but have no static name.
            if (!$node->class instanceof Name || !$node->name instanceof \PhpParser\Node\Identifier) {
                return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
            }

            $className = $node->class->toString();
            $constantName = $node->name->name;

            $specialClassName = \strtolower($className);
            if ($specialClassName === 'parent') {
                return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
            }

            $isEnclosingClass = $specialClassName === 'self' || $specialClassName === 'static';
            if ($isEnclosingClass) {
                if ($classStr === null || $parserContainer === null) {
                    return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
                }

                $className = self::findParentClassDeclaringConstant($classStr, $constantName, $parserContainer);
            }

            $className = '\\' . \ltrim($className, '\\');

            if (\strtolower($constantName) === 'class') {
                return $className;
            }

            // Reading the constant's value means compiling the declaring class into
            // this process. A parse run that opted out of reflection enrichment gets
            // the unresolved placeholder instead of an autoload.
            if (
                $parserContainer === null
                || $parserContainer->options()->reflectionEnrichment
            ) {
                // The class that contains the reference has been loaded already, or loading
                // it is not safe, see BasePHPClass::canAutoloadFromPhpNode().
                $isOwnConstant = $classStr !== null && \strcasecmp($className, '\\' . \ltrim($classStr, '\\')) === 0;

                try {
                    if (\class_exists($className, !$isOwnConstant)) {
                        if (!$isEnclosingClass && !$isOwnConstant) {
                            return \constant($className . '::' . $constantName);
                        }

                        // Unlike constant(), reflection reads what only the class itself can
                        // access, but the private constants of a parent are not among that.
                        $constant = new \ReflectionClassConstant($className, $constantName);

                        return $isOwnConstant || !$constant->isPrivate()
                            ? $constant->getValue()
                            : self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
                    }
                } catch (\Throwable $e) {
                    // constant() enforces the constant's visibility against
                    // this calling scope, so a private/protected constant
                    // throws \Error instead of returning its value here.
                    // An autoloader can throw anything.
                    return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
                }
            }
        }

        if ($node instanceof \PhpParser\Node\Expr\ConstFetch) {
            $nameStr = $node->name->toString();
            $parts = explode('\\', $nameStr);

            $returnTmp = \strtolower($parts[0]);
            if ($returnTmp === 'true') {
                return true;
            }
            if ($returnTmp === 'false') {
                return false;
            }
            if ($returnTmp === 'null') {
                return null;
            }

            $constantNameTmp = '\\' . $nameStr;
            if (
                \defined($constantNameTmp)
                &&
                (
                    $parserContainer === null
                    || $parserContainer->options()->reflectionEnrichment
                    || self::isPredefinedConstant($nameStr)
                )
            ) {
                return \constant($constantNameTmp);
            }
        }

        if (self::isConstantOperation($node)) {
            $evaluator = new ConstExprEvaluator(
                static function (Expr $operand) use ($classStr, $parserContainer): mixed {
                    // An operation arriving here is one the evaluator does not support.
                    $value = self::isConstantOperation($operand)
                        ? self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER
                        : self::getPhpParserValueFromNode($operand, $classStr, $parserContainer);
                    if ($value === self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER) {
                        throw new ConstExprEvaluationException('Unresolved operand');
                    }

                    return $value;
                }
            );

            try {
                return $evaluator->evaluateSilently($node);
            } catch (ConstExprEvaluationException) {
                return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
            }
        }

        return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
    }

    /**
     * An unknown element is null, but an unknown key or an unknown spread array would
     * change the keys of other elements, so that nothing is known about the array.
     *
     * @phpstan-param class-string|null $classStr
     *
     * @return array<mixed>|string Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER if the array is unknown
     */
    private static function getArrayValueFromNode(
        Array_ $node,
        ?string $classStr,
        ?ParserContainer $parserContainer
    ): array|string {
        $result = [];
        foreach ($node->items as $item) {
            if ($item === null) {
                continue;
            }

            $value = self::getPhpParserValueFromNode($item->value, $classStr, $parserContainer);
            if ($item->unpack) {
                if (!\is_array($value)) {
                    return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
                }
                $elements = $value;
            } else {
                $elements = [$value === self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER ? null : $value];
            }

            if ($item->key !== null) {
                $key = self::getArrayKeyFromNode($item->key, $classStr, $parserContainer);
                if ($key === null) {
                    return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
                }
                $result[$key] = $elements[0];

                continue;
            }

            foreach ($elements as $key => $element) {
                if (\is_string($key)) {
                    $result[$key] = $element;
                } elseif (\array_key_exists(\PHP_INT_MAX, $result)) {
                    // PHP itself rejects appending after the largest key.
                    return self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
                } else {
                    $result[] = $element;
                }
            }
        }

        return $result;
    }

    /**
     * The key PHP uses, which converts some types, or null if it is unknown or invalid.
     *
     * @phpstan-param class-string|null $classStr
     */
    private static function getArrayKeyFromNode(
        Expr $node,
        ?string $classStr,
        ?ParserContainer $parserContainer
    ): int|string|null {
        $key = self::getPhpParserValueFromNode($node, $classStr, $parserContainer);

        return match (true) {
            $key === self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER => null,
            $key === null => '',
            \is_int($key), \is_string($key) => $key,
            \is_bool($key) => (int) $key,
            \is_float($key) && \is_finite($key) && \abs($key) < \PHP_INT_MAX => (int) $key,
            default => null,
        };
    }

    /**
     * Whether PHP or an extension defines the constant, not the code running in this process.
     */
    private static function isPredefinedConstant(string $name): bool
    {
        static $predefined = null;
        if ($predefined === null) {
            $constants = \get_defined_constants(true);
            unset($constants['user']);
            $predefined = \array_merge(...\array_values($constants));
        }

        return \array_key_exists($name, $predefined);
    }

    /**
     * @phpstan-assert-if-true =Expr $node
     */
    private static function isConstantOperation(\PhpParser\Node $node): bool
    {
        return $node instanceof UnaryMinus
            || $node instanceof Expr\UnaryPlus
            || $node instanceof Expr\BooleanNot
            || $node instanceof Expr\BitwiseNot
            || $node instanceof Expr\BinaryOp
            || $node instanceof Expr\Ternary
            || $node instanceof Expr\ArrayDimFetch;
    }

    public static function normalizePhpType(string $type_string, bool $sort = false): ?string
    {
        $type_string_lower = \strtolower($type_string);

        /** @noinspection PhpSwitchCaseWithoutDefaultBranchInspection */
        switch ($type_string_lower) {
            case 'int':
            case 'void':
            case 'float':
            case 'string':
            case 'bool':
            case 'callable':
            case 'iterable':
            case 'array':
            case 'object':
            case 'true':
            case 'false':
            case 'null':
            case 'mixed':
            case 'never':
                return $type_string_lower;
        }

        /** @noinspection PhpSwitchCaseWithoutDefaultBranchInspection */
        switch ($type_string_lower) {
            case 'boolean':
                return 'bool';

            case 'integer':
                return 'int';

            case 'double':
            case 'real':
                return 'float';
        }

        if ($type_string === '') {
            return null;
        }

        if ($sort && \strpos($type_string, '|') !== false) {
            $type_string_exploded = \explode('|', $type_string);
            sort($type_string_exploded);
            $type_string = \implode('|', $type_string_exploded);
        }

        return $type_string;
    }

    /**
     * @param \PhpParser\Node|null $typeNode
     *
     * @return string|null
     */
    public static function typeNodeToString($typeNode): ?string
    {
        if ($typeNode === null) {
            return null;
        }

        if ($typeNode instanceof \PhpParser\Node\NullableType) {
            $innerType = self::typeNodeToString($typeNode->type);

            return $innerType !== null ? 'null|' . $innerType : 'null|mixed';
        }

        if ($typeNode instanceof \PhpParser\Node\UnionType) {
            $parts = [];

            foreach ($typeNode->types as $innerType) {
                if ($innerType instanceof \PhpParser\Node\IntersectionType) {
                    $innerIntersection = self::typeNodeToString($innerType);
                    $parts[] = $innerIntersection !== null ? '(' . $innerIntersection . ')' : 'mixed';

                    continue;
                }

                $parts[] = self::typeNodeToString($innerType) ?? 'mixed';
            }

            return \implode('|', $parts);
        }

        if ($typeNode instanceof \PhpParser\Node\IntersectionType) {
            $parts = [];

            foreach ($typeNode->types as $innerType) {
                $parts[] = self::typeNodeToString($innerType) ?? 'mixed';
            }

            return \implode('&', $parts);
        }

        if ($typeNode instanceof \PhpParser\Node\Name) {
            $typeString = $typeNode->toString();
            if (
                $typeString === 'self'
                ||
                $typeString === 'static'
                ||
                $typeString === 'parent'
            ) {
                return $typeString;
            }

            return '\\' . \ltrim($typeString, '\\');
        }

        if ($typeNode instanceof \PhpParser\Node\Identifier) {
            return self::normalizePhpType($typeNode->name) ?? $typeNode->name;
        }

        if (\method_exists($typeNode, 'toString')) {
            $typeString = $typeNode->toString();

            return self::normalizePhpType($typeString) ?? $typeString;
        }

        if (\property_exists($typeNode, 'name') && $typeNode->name) {
            $typeString = (string) $typeNode->name;

            return self::normalizePhpType($typeString) ?? $typeString;
        }

        return null;
    }

    /**
     * @param \phpDocumentor\Reflection\Type|\phpDocumentor\Reflection\Type[]|null $type
     *
     * @return string
     *
     * @psalm-suppress InvalidReturnType - false-positive from psalm
     */
    public static function parseDocTypeObject($type): string
    {
        if ($type === null) {
            return '';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Object_) {
            return $type->__toString();
        }

        if (\is_array($type) || $type instanceof \phpDocumentor\Reflection\Types\Compound) {
            $types = [];
            foreach ($type as $subType) {
                $types[] = self::parseDocTypeObject($subType);
            }

            /**
             * @psalm-suppress InvalidReturnStatement - false-positive from psalm
             */
            return \implode('|', $types);
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Array_) {
            $valueTypeTmp = $type->getValueType() . '';
            if ($valueTypeTmp !== 'mixed') {
                if (\strpos($valueTypeTmp, '|') !== false) {
                    $valueTypeTmpExploded = \explode('|', $valueTypeTmp);
                    $valueTypeTmp = '';
                    foreach ($valueTypeTmpExploded as $valueTypeTmpExplodedInner) {
                        $valueTypeTmp .= $valueTypeTmpExplodedInner . '[]|';
                    }

                    return \rtrim($valueTypeTmp, '|');
                }

                return $valueTypeTmp . '[]';
            }

            return 'array';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Null_) {
            return 'null';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Mixed_) {
            return 'mixed';
        }

        if ($type instanceof \phpDocumentor\Reflection\PseudoTypes\Scalar) {
            return 'string|int|float|bool';
        }

        if ($type instanceof \phpDocumentor\Reflection\PseudoTypes\True_) {
            return 'true';
        }

        if ($type instanceof \phpDocumentor\Reflection\PseudoTypes\False_) {
            return 'false';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Boolean) {
            return 'bool';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Callable_) {
            return 'callable';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Float_) {
            return 'float';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\String_) {
            return 'string';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Integer) {
            return 'int';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Void_) {
            return 'void';
        }

        if ($type instanceof \phpDocumentor\Reflection\Types\Resource_) {
            return 'resource';
        }

        return $type . '';
    }

    public static function createFunctionReflectionInstance(string $functionName): ReflectionFunction
    {
        static $FUNCTION_REFLECTION_INSTANCE = [];

        if (isset($FUNCTION_REFLECTION_INSTANCE[$functionName])) {
            return $FUNCTION_REFLECTION_INSTANCE[$functionName];
        }

        $reflection = new \ReflectionFunction($functionName);
        $FUNCTION_REFLECTION_INSTANCE[$functionName] = $reflection;

        return $reflection;
    }

    /**
     * @phpstan-param class-string $className
     *
     * @phpstan-return ReflectionClass<object>
     */
    public static function createClassReflectionInstance(string $className): ReflectionClass
    {
        static $CLASS_REFLECTION_INSTANCE = [];

        if (isset($CLASS_REFLECTION_INSTANCE[$className])) {
            return $CLASS_REFLECTION_INSTANCE[$className];
        }

        $reflection = new ReflectionClass($className);
        $CLASS_REFLECTION_INSTANCE[$className] = $reflection;

        return $reflection;
    }

    /**
     * Factory method for easy instantiation.
     *
     * @param string[] $additionalTags
     *
     * @phpstan-param array<string, class-string<\phpDocumentor\Reflection\DocBlock\Tag>> $additionalTags
     */
    public static function createDocBlockInstance(array $additionalTags = []): \phpDocumentor\Reflection\DocBlockFactoryInterface
    {
        static $DOC_BLOCK_FACTORY_INSTANCE = null;

        if ($DOC_BLOCK_FACTORY_INSTANCE !== null) {
            return $DOC_BLOCK_FACTORY_INSTANCE;
        }

        $DOC_BLOCK_FACTORY_INSTANCE = \phpDocumentor\Reflection\DocBlockFactory::createInstance($additionalTags);

        return $DOC_BLOCK_FACTORY_INSTANCE;
    }

    public static function modernPhpdocTokens(string $input): \PHPStan\PhpDocParser\Parser\TokenIterator
    {
        static $lastInput = null;
        static $lastTokens = [];

        // Every parameter of a function tokenizes the same docblock again.
        if ($lastInput === $input) {
            return new \PHPStan\PhpDocParser\Parser\TokenIterator($lastTokens);
        }

        $lastTokens = self::tokenizePhpdoc($input);
        $lastInput = $input;

        return new \PHPStan\PhpDocParser\Parser\TokenIterator($lastTokens);
    }

    /**
     * @return list<array{string, int, int}>
     */
    private static function tokenizePhpdoc(string $input): array
    {
        static $lexer = null;
        $lexer ??= new \PHPStan\PhpDocParser\Lexer\Lexer(new \PHPStan\PhpDocParser\ParserConfig([]));

        return $lexer->tokenize($input);
    }

    /**
     * The raw types of all parameters a docblock documents, by parameter name.
     *
     * Standard (@param) and extended (@phpstan-param / @psalm-param) content is kept
     * separately, so that callers can prefer the more specific annotation regardless of
     * the tag order. The last tag of a parameter wins.
     *
     * @return array{standard: array<array-key, string>, extended: array<array-key, string>}
     */
    public static function phpdocParamContents(string $docComment): array
    {
        static $lastDocComment = null;
        static $lastContents = ['standard' => [], 'extended' => []];

        // Every parameter of a function asks for the same docblock again.
        if ($lastDocComment === $docComment) {
            return $lastContents;
        }

        $contents = ['standard' => [], 'extended' => []];
        if (\str_contains($docComment, '@param') || \str_contains($docComment, '-param')) {
            $currentTarget = null;
            $currentContent = '';

            foreach (self::modernPhpdocTokens($docComment)->getTokens() as $token) {
                $content = $token[0];

                if ($content === '@param') {
                    $currentTarget = 'standard';
                    $currentContent = '';
                } elseif ($content === '@psalm-param' || $content === '@phpstan-param') {
                    $currentTarget = 'extended';
                    $currentContent = '';
                } elseif ($currentTarget !== null) {
                    // The first variable behind the tag is the parameter it documents.
                    if (\strlen($content) > 1 && $content[0] === '$') {
                        $contents[$currentTarget][\substr($content, 1)] = \trim($currentContent);
                        $currentTarget = null;
                    } else {
                        $currentContent .= $content;
                    }
                }
            }
        }

        $lastDocComment = $docComment;
        $lastContents = $contents;

        return $contents;
    }

    /**
     * @throws \PHPStan\PhpDocParser\Parser\ParserException
     */
    public static function modernPhpdoc(string $input): string
    {
        static $cache = [];

        if (isset($cache[$input])) {
            return $cache[$input];
        }

        // Do not go through modernPhpdocTokens(): that would evict the current docblock.
        $result = self::parseModernPhpdocTokens(
            new \PHPStan\PhpDocParser\Parser\TokenIterator(self::tokenizePhpdoc($input))
        );

        if (\count($cache) >= self::MAX_PHPDOC_TYPE_CACHE_ENTRIES) {
            $cache = [];
        }

        return $cache[$input] = $result;
    }

    public static function recoverBrokenPhpdocType(string $input): ?string
    {
        $tokens = self::modernPhpdocTokens($input)->getTokens();
        if ($tokens === []) {
            return null;
        }

        $candidateTokens = [];
        foreach ($tokens as $token) {
            if ($token[0] !== '') {
                $candidateTokens[] = $token;
            }
        }

        if ($candidateTokens === []) {
            return null;
        }

        $endToken = $tokens[\count($tokens) - 1];
        $minCandidateCount = \max(1, \count($candidateTokens) - self::MAX_BROKEN_PHPDOC_RECOVERY_ATTEMPTS + 1);

        for ($i = \count($candidateTokens); $i >= $minCandidateCount; --$i) {
            $candidate = \array_slice($candidateTokens, 0, $i);
            if (\trim(\implode('', \array_column($candidate, 0))) === '') {
                return null;
            }

            try {
                return self::parseModernPhpdocTokens(
                    new \PHPStan\PhpDocParser\Parser\TokenIterator(
                        [
                            ...$candidate,
                            $endToken,
                        ]
                    )
                );
            } catch (\PHPStan\PhpDocParser\Parser\ParserException $e) {
                continue;
            }
        }

        return null;
    }

    /**
     * @throws \PHPStan\PhpDocParser\Parser\ParserException
     */
    private static function parseModernPhpdocTokens(\PHPStan\PhpDocParser\Parser\TokenIterator $tokens): string
    {
        static $TYPE_PARSER = null;

        if ($TYPE_PARSER === null) {
            $config = new \PHPStan\PhpDocParser\ParserConfig([]);
            $TYPE_PARSER = new \PHPStan\PhpDocParser\Parser\TypeParser($config, new \PHPStan\PhpDocParser\Parser\ConstExprParser($config));
        }

        $typeNode = $TYPE_PARSER->parse($tokens);

        $result = (string) $typeNode;

        // PHPStan v2 wraps top-level union/intersection nodes in outer
        // parentheses, e.g. "(int | string)".  Strip exactly one balanced
        // pair of outer parens so we don't mangle DNF types such as
        // "((Foo & Bar) | null)" → "(Foo & Bar)|null".
        if (
            \strlen($result) >= 2
            && $result[0] === '('
            && $result[\strlen($result) - 1] === ')'
        ) {
            $result = \substr($result, 1, -1);
        }

        return \str_replace(
            [
                ' | ',
            ],
            [
                '|',
            ],
            $result
        );
    }

    /**
     * Returns number of cpu cores available for parallelisation.
     *
     * @return int<1, max>
     */
    public static function getCpuCores(): int
    {
        static $cores = null;
        if ($cores === null) {
            $cores = (new \Fidry\CpuCoreCounter\CpuCoreCounter())->getAvailableForParallelisation()->availableCpus;
        }

        return $cores;
    }

    /**
     * Extract PHPAttribute instances from AST node attribute groups.
     *
     * @param \PhpParser\Node\AttributeGroup[]                          $attrGroups
     * @param \voku\SimplePhpParser\Parsers\Helper\ParserContainer|null $parserContainer
     *
     * @throws Error for an attribute PHP rejects
     *
     * @return PHPAttribute[]
     */
    public static function extractAttributesFromAstNode(array $attrGroups, ?ParserContainer $parserContainer = null): array
    {
        $result = [];
        foreach ($attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                // If NameResolver has already resolved the name to FullyQualified,
                // use that; otherwise check resolvedName attribute, then fall back
                if ($attr->name instanceof \PhpParser\Node\Name\FullyQualified) {
                    $name = $attr->name->toString();
                } else {
                    $resolvedName = $attr->name->getAttribute('resolvedName');
                    if ($resolvedName instanceof \PhpParser\Node\Name) {
                        $name = $resolvedName->toString();
                    } else {
                        $name = $attr->name->toString();
                    }
                }

                $arguments = [];
                foreach ($attr->args as $arg) {
                    // php-parser accepts "#[Attr(...)]", PHP does not.
                    if (!$arg instanceof Arg) {
                        throw new Error('Cannot create Closure as attribute argument', $attr->getAttributes());
                    }

                    $argValue = self::getPhpAttributeArgumentValue($arg->value, $parserContainer);

                    if ($arg->name !== null) {
                        $arguments[$arg->name->name] = $argValue;
                    } else {
                        $arguments[] = $argValue;
                    }
                }

                $result[] = new PHPAttribute($name, $arguments);
            }
        }

        return $result;
    }

    /**
     * Evaluate an attribute argument without loading application code.
     *
     * PHP-Parser's ConstExprEvaluator handles context-free constant expressions, including nested
     * arrays with their original keys. Expressions that require external context are retained as
     * PHPAttributeExpression values rather than collapsed to a misleading scalar or null.
     *
     * @return mixed
     */
    private static function getPhpAttributeArgumentValue(
        Expr $expression,
        ?ParserContainer $parserContainer = null
    ): mixed {
        if ($expression instanceof Array_) {
            $result = [];
            foreach ($expression->items as $item) {
                if ($item === null || $item->unpack) {
                    return self::attributeExpressionFromNode($expression);
                }

                $value = self::getPhpAttributeArgumentValue($item->value, $parserContainer);
                if ($item->key === null) {
                    if (\array_key_exists(PHP_INT_MAX, $result)) {
                        return self::attributeExpressionFromNode($expression);
                    }

                    $result[] = $value;

                    continue;
                }

                $key = self::getPhpAttributeArgumentValue($item->key, $parserContainer);
                if ($key instanceof PHPAttributeExpression || \is_array($key) || \is_object($key)) {
                    return self::attributeExpressionFromNode($expression);
                }

                if (\is_bool($key)) {
                    $key = (int) $key;
                } elseif (\is_float($key)) {
                    $key = (int) $key;
                } elseif ($key === null) {
                    $key = '';
                } elseif (!\is_int($key) && !\is_string($key)) {
                    return self::attributeExpressionFromNode($expression);
                }

                $result[$key] = $value;
            }

            return $result;
        }

        $evaluator = new ConstExprEvaluator(
            static function (Expr $unresolved) use ($parserContainer): mixed {
                if (
                    $unresolved instanceof ClassConstFetch
                    &&
                    $unresolved->class instanceof Name
                    &&
                    $unresolved->name instanceof \PhpParser\Node\Identifier
                ) {
                    $className = $unresolved->class->toString();
                    if (
                        \strtolower($unresolved->name->name) === 'class'
                        &&
                        !\in_array(\strtolower($className), ['self', 'static', 'parent'], true)
                    ) {
                        return '\\' . \ltrim($className, '\\');
                    }
                }

                $resolved = self::resolvePhpAttributeValueOrExpression($unresolved, $parserContainer);
                if ($resolved instanceof PHPAttributeExpression) {
                    throw new ConstExprEvaluationException('Unresolved attribute expression');
                }

                return $resolved;
            }
        );

        try {
            return $evaluator->evaluateSilently($expression);
        } catch (ConstExprEvaluationException) {
            return self::attributeExpressionFromNode($expression);
        }
    }

    private static function resolvePhpAttributeValueOrExpression(
        Expr $expression,
        ?ParserContainer $parserContainer
    ): mixed {
        if ($parserContainer !== null && !$parserContainer->options()->reflectionEnrichment) {
            return self::attributeExpressionFromNode($expression);
        }

        $resolved = self::getPhpParserValueFromNode($expression, null, $parserContainer);
        if ($resolved !== self::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER) {
            return $resolved;
        }

        return self::attributeExpressionFromNode($expression);
    }

    private static function attributeExpressionFromNode(Expr $expression): PHPAttributeExpression
    {
        static $prettyPrinter;
        if (!$prettyPrinter instanceof Standard) {
            $prettyPrinter = new Standard();
        }

        return new PHPAttributeExpression($prettyPrinter->prettyPrintExpr($expression));
    }

    /**
     * Extract PHPAttribute instances from a Reflection object that supports getAttributes().
     *
     * @param \ReflectionClass<object>|\ReflectionMethod|\ReflectionProperty|\ReflectionClassConstant|\ReflectionParameter|\ReflectionFunction $reflection
     *
     * @return PHPAttribute[]
     */
    public static function extractAttributesFromReflection($reflection): array
    {
        $result = [];
        foreach ($reflection->getAttributes() as $attr) {
            $result[] = new PHPAttribute($attr->getName(), $attr->getArguments());
        }

        return $result;
    }

    private static function findParentClassDeclaringConstant(
        string $classStr,
        string $constantName,
        ParserContainer $parserContainer
    ): string {
        $visited = [];
        $current = $classStr;

        // Follow the `extends` chain upwards; the visited set also ends a chain that loops back on itself.
        while ($current !== null && !isset($visited[$current])) {
            $visited[$current] = true;

            $class = $parserContainer->getClass($current);
            if ($class === null) {
                break;
            }

            if ($class->name && isset($class->constants[$constantName])) {
                return $class->name;
            }

            $current = $class->parentClass;
        }

        return $classStr;
    }
}
