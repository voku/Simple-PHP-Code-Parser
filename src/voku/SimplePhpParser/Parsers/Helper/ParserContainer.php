<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Helper;

use voku\SimplePhpParser\Model\BasePHPClass;
use voku\SimplePhpParser\Model\BasePHPElement;
use voku\SimplePhpParser\Model\PHPClass;
use voku\SimplePhpParser\Model\PHPConst;
use voku\SimplePhpParser\Model\PHPEnum;
use voku\SimplePhpParser\Model\PHPFunction;
use voku\SimplePhpParser\Model\PHPInterface;
use voku\SimplePhpParser\Model\PHPTrait;

class ParserContainer
{
    private const COLLECTIONS = ['traits', 'classes', 'interfaces', 'enums', 'constants', 'functions'];

    /**
     * @var \voku\SimplePhpParser\Model\PHPConst[]
     *
     * @phpstan-var array<string, PHPConst>
     */
    private array $constants = [];

    /**
     * @var \voku\SimplePhpParser\Model\PHPFunction[]
     *
     * @phpstan-var array<string, PHPFunction>
     */
    private array $functions = [];

    /**
     * @var \voku\SimplePhpParser\Model\PHPClass[]
     *
     * @phpstan-var array<string, PHPClass>
     */
    private array $classes = [];

    /**
     * @var \voku\SimplePhpParser\Model\PHPTrait[]
     *
     * @phpstan-var array<string, PHPTrait>
     */
    private array $traits = [];

    /**
     * @var \voku\SimplePhpParser\Model\PHPInterface[]
     *
     * @phpstan-var array<string, PHPInterface>
     */
    private array $interfaces = [];

    /**
     * @var \voku\SimplePhpParser\Model\PHPEnum[]
     *
     * @phpstan-var array<string, PHPEnum>
     */
    private array $enums = [];

    /**
     * @var string[]
     */
    private array $parse_errors = [];

    private ParserOptions $options;

    public function __construct(?ParserOptions $options = null)
    {
        $this->options = $options ?? ParserOptions::default();
    }

    /**
     * How much of the model this parse run fills in from the running runtime.
     *
     * Every model object already carries the container, so this is where the
     * per-run choice reaches the code that would otherwise autoload and reflect.
     */
    public function options(): ParserOptions
    {
        return $this->options;
    }

    /**
     * @return \voku\SimplePhpParser\Model\PHPConst[]
     */
    public function getConstants(): array
    {
        return $this->constants;
    }

    /**
     * @return string[]
     */
    public function getParseErrors(): array
    {
        return $this->parse_errors;
    }

    public function addConstant(PHPConst $constant): void
    {
        $this->constants[$constant->name] = $constant;
    }

    /**
     * @return \voku\SimplePhpParser\Model\PHPFunction[]
     */
    public function getFunctions(): array
    {
        return $this->functions;
    }

    /**
     * @param bool $skipDeprecatedFunctions
     * @param bool $skipFunctionsWithLeadingUnderscore
     *
     * @return array<mixed>
     *
     * @psalm-return array<string, array{
     *     fullDescription: string,
     *     line: null|int,
     *     file: null|string,
     *     error: string,
     *     is_deprecated: bool,
     *     is_meta: bool,
     *     is_internal: bool,
     *     is_removed: bool,
     *     paramsTypes: array<string, array{
     *         type?: null|string,
     *         typeFromPhpDoc?: null|string,
     *         typeFromPhpDocExtended?: null|string,
     *         typeFromPhpDocSimple?: null|string,
     *         typeFromPhpDocMaybeWithComment?: null|string,
     *         typeFromDefaultValue?: null|string
     *     }>,
     *     returnTypes: array{
     *         type: null|string,
     *         typeFromPhpDoc: null|string,
     *         typeFromPhpDocExtended: null|string,
     *         typeFromPhpDocSimple: null|string,
     *         typeFromPhpDocMaybeWithComment: null|string
     *     },
     *     paramsPhpDocRaw: array<string, null|string>,
     *     returnPhpDocRaw: null|string
     *  }>
     */
    public function getFunctionsInfo(
        bool $skipDeprecatedFunctions = false,
        bool $skipFunctionsWithLeadingUnderscore = false
    ): array {
        // init
        $allInfo = [];

        foreach ($this->functions as $function) {
            if ($skipDeprecatedFunctions && $function->hasDeprecatedTag) {
                continue;
            }

            if ($skipFunctionsWithLeadingUnderscore && \strpos($function->name, '_') === 0) {
                continue;
            }

            $paramsTypes = [];
            foreach ($function->parameters as $tagParam) {
                $paramsTypes[$tagParam->name]['type'] = $tagParam->type;
                $paramsTypes[$tagParam->name]['typeFromPhpDocMaybeWithComment'] = $tagParam->typeFromPhpDocMaybeWithComment;
                $paramsTypes[$tagParam->name]['typeFromPhpDoc'] = $tagParam->typeFromPhpDoc;
                $paramsTypes[$tagParam->name]['typeFromPhpDocSimple'] = $tagParam->typeFromPhpDocSimple;
                $paramsTypes[$tagParam->name]['typeFromPhpDocExtended'] = $tagParam->typeFromPhpDocExtended;
                $paramsTypes[$tagParam->name]['typeFromDefaultValue'] = $tagParam->typeFromDefaultValue;
            }

            $returnTypes = [];
            $returnTypes['type'] = $function->returnType;
            $returnTypes['typeFromPhpDocMaybeWithComment'] = $function->returnTypeFromPhpDocMaybeWithComment;
            $returnTypes['typeFromPhpDoc'] = $function->returnTypeFromPhpDoc;
            $returnTypes['typeFromPhpDocSimple'] = $function->returnTypeFromPhpDocSimple;
            $returnTypes['typeFromPhpDocExtended'] = $function->returnTypeFromPhpDocExtended;

            $paramsPhpDocRaw = [];
            foreach ($function->parameters as $tagParam) {
                $paramsPhpDocRaw[$tagParam->name] = $tagParam->phpDocRaw;
            }

            $infoTmp = [];
            $infoTmp['fullDescription'] = \trim($function->summary . "\n\n" . $function->description);
            $infoTmp['paramsTypes'] = $paramsTypes;
            $infoTmp['returnTypes'] = $returnTypes;
            $infoTmp['paramsPhpDocRaw'] = $paramsPhpDocRaw;
            $infoTmp['returnPhpDocRaw'] = $function->returnPhpDocRaw;
            $infoTmp['line'] = $function->line;
            $infoTmp['file'] = $function->file;
            $infoTmp['error'] = \implode("\n", $function->parseError);
            foreach ($function->parameters as $parameter) {
                $infoTmp['error'] .= ($infoTmp['error'] ? "\n" : '') . \implode("\n", $parameter->parseError);
            }
            $infoTmp['is_deprecated'] = $function->hasDeprecatedTag;
            $infoTmp['is_meta'] = $function->hasMetaTag;
            $infoTmp['is_internal'] = $function->hasInternalTag;
            $infoTmp['is_removed'] = $function->hasRemovedTag;

            $allInfo[$function->name] = $infoTmp;
        }

        \asort($allInfo);

        return $allInfo;
    }

    public function addFunction(PHPFunction $function): void
    {
        $this->functions[$function->name] = $function;
    }

    /**
     * @param string $name
     *
     * @return \voku\SimplePhpParser\Model\PHPClass|null
     */
    public function getClass(string $name): ?PHPClass
    {
        return $this->classes[$name] ?? null;
    }

    /**
     * @return \voku\SimplePhpParser\Model\PHPClass[]
     */
    public function getClasses(): array
    {
        return $this->classes;
    }

    /**
     * @return \voku\SimplePhpParser\Model\PHPClass[]
     */
    public function &getClassesByReference(): array
    {
        return $this->classes;
    }

    /**
     * @param array<string, \voku\SimplePhpParser\Model\PHPInterface> $interfaces
     */
    public function setInterfaces($interfaces): void
    {
        foreach ($interfaces as $name => $interface) {
            $this->interfaces[$name] = $interface;
        }
    }

    /**
     * @param array<string, \voku\SimplePhpParser\Model\PHPConst> $constants
     */
    public function setConstants($constants): void
    {
        foreach ($constants as $name => $constant) {
            $this->constants[$name] = $constant;
        }
    }

    /**
     * @param array<string, \voku\SimplePhpParser\Model\PHPFunction> $functions
     */
    public function setFunctions($functions): void
    {
        foreach ($functions as $name => $function) {
            $this->functions[$name] = $function;
        }
    }

    /**
     * @param array<string, \voku\SimplePhpParser\Model\PHPClass> $classes
     */
    public function setClasses($classes): void
    {
        foreach ($classes as $className => $class) {
            $this->classes[$className] = $class;
        }
    }

    /**
     * @param array<string, \voku\SimplePhpParser\Model\PHPTrait> $traits
     */
    public function setTraits($traits): void
    {
        foreach ($traits as $traitName => $trait) {
            $this->traits[$traitName] = $trait;
        }
    }

    /**
     * Merge parallel worker results into what a sequential run produces: when several
     * files declare the same name, the last declaration wins but keeps the position of
     * the first one.
     *
     * @param list<self>                                            $sources
     * @param list<array<string, array<array-key, array{int, int}>>> $positions first declaration (file index, index within the file)
     *                                                                         per source, collection and name
     * @param array<string, int>                                    $fileOrder
     *
     * @internal
     */
    public function mergeWorkerResults(array $sources, array $positions, array $fileOrder): void
    {
        foreach (self::COLLECTIONS as $collection) {
            $merged = [];
            $first = [];
            foreach ($sources as $index => $source) {
                foreach ($source->{$collection} as $name => $element) {
                    $position = $positions[$index][$collection][$name] ?? [\PHP_INT_MAX, 0];
                    $first[$name] = isset($first[$name]) ? \min($first[$name], $position) : $position;

                    $merged[$name] = isset($merged[$name])
                        ? self::mergeDeclarations($merged[$name], $element, $fileOrder)
                        : $element;
                }
            }

            \asort($first);
            foreach (\array_keys($first) as $name) {
                $this->{$collection}[$name] = $merged[$name];
            }
        }
    }

    /**
     * @template T of BasePHPElement
     *
     * @param T                  $left
     * @param T                  $right
     * @param array<string, int> $fileOrder
     *
     * @return T the last declaration
     */
    private static function mergeDeclarations(BasePHPElement $left, BasePHPElement $right, array $fileOrder): BasePHPElement
    {
        // Declarations of the same file come from the same worker and are in order already.
        $declarations = [...$left->earlierDeclarations, $left, ...$right->earlierDeclarations, $right];
        \usort(
            $declarations,
            static fn (BasePHPElement $a, BasePHPElement $b): int => ($fileOrder[$a->file ?? ''] ?? -1) <=> ($fileOrder[$b->file ?? ''] ?? -1)
        );

        foreach ($declarations as $declaration) {
            $declaration->earlierDeclarations = [];
        }

        $last = \array_pop($declarations);
        $last->earlierDeclarations = $declarations;

        return $last;
    }

    /**
     * Record where names that are new since the last call were declared first.
     *
     * @param array<string, array<array-key, array{int, int}>> $positions
     *
     * @internal
     */
    public function recordFirstPositions(array &$positions, int $fileIndex): void
    {
        foreach (self::COLLECTIONS as $collection) {
            $known = \count($positions[$collection] ?? []);
            if (\count($this->{$collection}) === $known) {
                continue;
            }

            foreach (\array_slice(\array_keys($this->{$collection}), $known) as $index => $name) {
                $positions[$collection][$name] = [$fileIndex, $index];
            }
        }
    }

    public function addException(\Exception $exception): void
    {
        $this->parse_errors[] = $exception->getFile() . ':' . $exception->getLine() . ' | ' . $exception->getMessage();
    }

    public function setParseError(ParserErrorHandler $error): void
    {
        foreach ($error->getErrors() as $errorInner) {
            // getFile() and getLine() are where the error was created, not where the source is broken.
            $line = $errorInner->getStartLine();
            $this->parse_errors[] = ($error->fileName ?? '?') . ':' . ($line > 0 ? $line : '?') . ' | ' . $errorInner->getMessage();
        }
    }

    public function addClass(PHPClass $class): void
    {
        $this->classes[$class->name ?: self::anonymousKey($class, $this->classes)] = $class;
    }

    /**
     * Key for a class-like without a name, derived from where it is declared.
     *
     * Do not serialize the model here: it references this container, so that would
     * serialize everything parsed so far for each anonymous class.
     *
     * @param array<string, BasePHPClass> $existing
     */
    private static function anonymousKey(BasePHPClass $element, array $existing): string
    {
        $key = \hash('sha256', \implode("\0", [
            $element::class,
            $element->file ?? '',
            $element->line ?? '',
            $element->startFilePos ?? '',
            $element->endFilePos ?? '',
        ]));

        // Several elements can share a position when the lexer exposes only lines.
        while (isset($existing[$key])) {
            $key = \hash('sha256', $key);
        }

        return $key;
    }

    /**
     * @param string $name
     *
     * @return \voku\SimplePhpParser\Model\PHPTrait|null
     */
    public function getTrait(string $name): ?PHPTrait
    {
        return $this->traits[$name] ?? null;
    }

    /**
     * @return \voku\SimplePhpParser\Model\PHPTrait[]
     */
    public function getTraits(): array
    {
        return $this->traits;
    }

    public function addTrait(PHPTrait $trait): void
    {
        $this->traits[$trait->name ?: self::anonymousKey($trait, $this->traits)] = $trait;
    }

    /**
     * @param string $name
     *
     * @return \voku\SimplePhpParser\Model\PHPInterface|null
     */
    public function getInterface(string $name): ?PHPInterface
    {
        return $this->interfaces[$name] ?? null;
    }

    /**
     * @return \voku\SimplePhpParser\Model\PHPInterface[]
     */
    public function getInterfaces(): array
    {
        return $this->interfaces;
    }

    public function addInterface(PHPInterface $interface): void
    {
        $this->interfaces[$interface->name ?: self::anonymousKey($interface, $this->interfaces)] = $interface;
    }

    /**
     * @param string $name
     *
     * @return \voku\SimplePhpParser\Model\PHPEnum|null
     */
    public function getEnum(string $name): ?PHPEnum
    {
        return $this->enums[$name] ?? null;
    }

    /**
     * @return \voku\SimplePhpParser\Model\PHPEnum[]
     */
    public function getEnums(): array
    {
        return $this->enums;
    }

    public function addEnum(PHPEnum $enum): void
    {
        $this->enums[$enum->name ?: self::anonymousKey($enum, $this->enums)] = $enum;
    }

    /**
     * @param array<string, \voku\SimplePhpParser\Model\PHPEnum> $enums
     */
    public function setEnums(array $enums): void
    {
        foreach ($enums as $name => $enum) {
            $this->enums[$name] = $enum;
        }
    }
}
