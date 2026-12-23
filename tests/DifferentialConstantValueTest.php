<?php

declare(strict_types=1);

namespace voku\tests;

use PHPUnit\Framework\TestCase;
use voku\SimplePhpParser\Model\PHPEnum;
use voku\SimplePhpParser\Parsers\Helper\ParserContainer;
use voku\SimplePhpParser\Parsers\Helper\ParserOptions;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * Compares the constants and default values the parser reports with those PHP has itself
 * after loading the same file. PHP is the reference, so no expected value is written down.
 *
 * A value that differs is always an error. One that is reported as unknown is only
 * an error where the parser has everything it needs to know it.
 *
 * @internal
 */
final class DifferentialConstantValueTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/fixtures/constant-values/';

    /**
     * Values that are unknown even with reflection enrichment. It does not read the
     * defaults of instance properties, nor constants outside a class.
     */
    private const UNKNOWN_WITH_REFLECTION = [
        'php81.php' => [
            '\\' . self::FIXTURE_NAMESPACE . 'REFERENCE_TO_NAMESPACED',
            'References::$ofParent',
            'References::$ofInterface',
            'References::$magic',
        ],
    ];

    private const FIXTURE_NAMESPACE = 'voku\tests\fixtures\ConstantValues\\';

    /**
     * @dataProvider provideFixtures
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideFixtures')]
    public function testReflectionEnrichmentKnowsWhatPhpKnows(string $file, int $phpVersion): void
    {
        $values = $this->compare($file, $phpVersion, null);

        self::assertSame([], $values['wrong']);
        self::assertSame(self::UNKNOWN_WITH_REFLECTION[$file] ?? [], $values['unknown']);
    }

    /**
     * @dataProvider provideFixtures
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideFixtures')]
    public function testAstOnlyIsRightOrReportsTheValueAsUnknown(string $file, int $phpVersion): void
    {
        $values = $this->compare($file, $phpVersion, ParserOptions::astOnly());

        self::assertSame([], $values['wrong']);
        // No application code is needed for these.
        self::assertSame([], \preg_grep('/^Literals::|::LITERAL\b/', $values['unknown']));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideFixtures(): iterable
    {
        yield 'other-file.php' => ['other-file.php', 80100];
        yield 'php81.php' => ['php81.php', 80100];
        yield 'php82.php' => ['php82.php', 80200];
        yield 'php83.php' => ['php83.php', 80300];
    }

    /**
     * @return array{wrong: list<string>, unknown: list<string>}
     */
    private function compare(string $file, int $phpVersion, ?ParserOptions $options): array
    {
        if (\PHP_VERSION_ID < $phpVersion) {
            self::markTestSkipped('This PHP version cannot load the fixture.');
        }

        // Trusted fixtures of this repository.
        require_once self::DIRECTORY . 'other-file.php';
        require_once self::DIRECTORY . $file;

        $container = PhpCodeParser::getFromFile(self::DIRECTORY . $file, options: $options);
        self::assertSame([], $container->getParseErrors());

        $result = ['wrong' => [], 'unknown' => []];
        $count = 0;
        foreach ($this->valuePairs($container) as $name => [$reported, $isReported, $native]) {
            ++$count;
            if (!$isReported && $native !== null) {
                $result['unknown'][] = $name;
            } else {
                $this->compareValue($name, $reported, $native, $result);
            }
        }
        self::assertGreaterThan(3, $count);

        return $result;
    }

    /**
     * @return iterable<string, array{mixed, bool, mixed}> the reported value, whether there is one, and the value PHP has
     */
    private function valuePairs(ParserContainer $container): iterable
    {
        foreach ($container->getConstants() as $constant) {
            yield $constant->name => [
                $constant->value,
                $constant->value !== null || $constant->type === 'null',
                \constant($constant->name),
            ];
        }

        $models = [
            ...\array_values($container->getClasses()),
            ...\array_values($container->getInterfaces()),
            ...\array_values($container->getTraits()),
            ...\array_values($container->getEnums()),
        ];
        foreach ($models as $model) {
            $class = new \ReflectionClass((string) $model->name);
            // Reflection adds the parent classes and used traits of other files.
            if (!\str_starts_with($class->getName(), self::FIXTURE_NAMESPACE)) {
                continue;
            }
            $prefix = $class->getShortName() . '::';

            foreach ($model->constants as $name => $constant) {
                $native = $class->getReflectionConstant($name);
                self::assertInstanceOf(\ReflectionClassConstant::class, $native, $prefix . $name);
                yield $prefix . $name => [
                    $constant->value,
                    $constant->value !== null || $constant->type === 'null',
                    $native->getValue(),
                ];
            }

            foreach ($model->properties ?? [] as $name => $property) {
                yield "{$prefix}\${$name}" => [
                    $property->defaultValue,
                    $property->defaultValue !== null || $property->typeFromDefaultValue === 'null',
                    $class->getProperty($name)->getDefaultValue(),
                ];
            }

            foreach ($model->methods as $method) {
                foreach ($method->parameters as $parameter) {
                    $native = new \ReflectionParameter([$class->getName(), (string) $method->name], $parameter->name);
                    if ($native->isDefaultValueAvailable()) {
                        yield "{$prefix}{$method->name}(\${$parameter->name})" => [
                            $parameter->defaultValue,
                            $parameter->defaultValue !== null || $parameter->typeFromDefaultValue === 'null',
                            $native->getDefaultValue(),
                        ];
                    }
                }
            }

            if ($model instanceof PHPEnum) {
                foreach ($model->cases as $name => $value) {
                    $case = \constant($class->getName() . '::' . $name);

                    yield "{$prefix}case {$name}" => [$value, $value !== null, $case instanceof \BackedEnum ? $case->value : null];
                }
            }
        }
    }

    /**
     * @param array{wrong: list<string>, unknown: list<string>} $result
     */
    private function compareValue(string $name, mixed $reported, mixed $native, array &$result): void
    {
        if (!\is_array($reported) || !\is_array($native)) {
            if ($this->withoutLeadingBackslash($reported, $native) !== $native) {
                $result['wrong'][] = $name . ': ' . \var_export($reported, true) . ' instead of ' . \var_export($native, true);
            }

            return;
        }

        $keys = [];
        foreach (\array_keys($reported) as $index => $key) {
            $keys[] = $this->withoutLeadingBackslash($key, \array_keys($native)[$index] ?? null);
        }
        if ($keys !== \array_keys($native)) {
            $result['wrong'][] = $name . ' has the keys ' . \json_encode($keys) . ' instead of ' . \json_encode(\array_keys($native));

            return;
        }

        foreach (\array_combine($keys, $reported) as $key => $value) {
            if ($value === null && $native[$key] !== null) {
                $result['unknown'][] = "{$name}[{$key}]";
            } else {
                $this->compareValue("{$name}[{$key}]", $value, $native[$key], $result);
            }
        }
    }

    /**
     * The parser writes the value of Foo::class as "\Foo".
     */
    private function withoutLeadingBackslash(mixed $reported, mixed $native): mixed
    {
        return \is_string($native) && $reported === '\\' . $native ? $native : $reported;
    }
}
