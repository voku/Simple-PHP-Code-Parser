<?php

declare(strict_types=1);

namespace voku\tests;

use PHPUnit\Framework\TestCase;
use voku\SimplePhpParser\Model\BasePHPClass;
use voku\SimplePhpParser\Model\BasePHPElement;
use voku\SimplePhpParser\Model\PHPMethod;
use voku\SimplePhpParser\Parsers\Helper\ParserContainer;
use voku\SimplePhpParser\Parsers\Helper\ParserOptions;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * Covers what consumers of ParserOptions::astOnly() would otherwise have to read from the source themselves.
 *
 * @internal
 */
final class DeclarationDiscoveryTest extends TestCase
{
    public function testDefaultValuesKeepTheirSource(): void
    {
        $code = <<<'CODE'
            <?php
            namespace Ünïcode;
            // ÄÖÜ: the offsets are bytes
            function f(
                $required,
                $null = null,
                $unknown = UNKNOWN,
                int $flags = SORT_REGULAR | \SORT_FLAG_CASE,
                int $hex = 0x1F,
                array $list = [
                    'a' => self::A, // comment
                    'b',
                ],
                string $text = "x\n",
                &...$rest
            ) {
                return $flags;
            }
            CODE;

        $expected = [
            'required' => [false, null],
            'null'     => [true, 'null'],
            'unknown'  => [true, 'UNKNOWN'],
            'flags'    => [true, 'SORT_REGULAR | \SORT_FLAG_CASE'],
            'hex'      => [true, '0x1F'],
            'list'     => [true, "[\n        'a' => self::A, // comment\n        'b',\n    ]"],
            'text'     => [true, '"x\n"'],
            'rest'     => [false, null],
        ];

        // The nested function makes the parser read the body, too.
        foreach ([$code, \str_replace('return $flags;', 'function nested($x = 1) {}', $code)] as $source) {
            $parameters = PhpCodeParser::getFromString($source, [], ParserOptions::astOnly())->getFunctions()['Ünïcode\f']->parameters;

            static::assertSame($expected, self::readDefaults($parameters));
            static::assertNull($parameters['unknown']->defaultValue);
        }
    }

    public function testDefaultValuesOfMethodsWithAndWithoutReflection(): void
    {
        $code = '<?php class DefaultSourceFixture { public function __construct(private int $a, protected ?int $b = null, public $c = \PHP_INT_SIZE) {} }';

        foreach ([ParserOptions::astOnly(), ParserOptions::default()] as $options) {
            $class = PhpCodeParser::getFromString($code, [], $options)->getClasses()['DefaultSourceFixture'];

            static::assertSame(
                ['a' => [false, null], 'b' => [true, 'null'], 'c' => [true, '\PHP_INT_SIZE']],
                self::readDefaults($class->methods['__construct']->parameters)
            );
        }
    }

    public function testDefaultValuesFromReflectionHaveNoSource(): void
    {
        $code = '<?php class ReflectedDefaultFixture extends \ArrayObject { public function own($x = 1) {} }';
        eval(\substr($code, 5));

        $methods = PhpCodeParser::getFromString($code)->getClasses()['ReflectedDefaultFixture']->methods;

        static::assertSame(['x' => [true, '1']], self::readDefaults($methods['own']->parameters));
        static::assertSame(['key' => [false, null]], self::readDefaults($methods['offsetGet']->parameters));
        static::assertSame(['flags' => [true, null]], self::readDefaults($methods['asort']->parameters));
    }

    public function testRepeatedTagsAreKept(): void
    {
        $code = <<<'CODE'
            <?php
            /**
             * @prefer-ref $a
             * @alias bar
             * @prefer-ref $b
             */
            function foo($a, $b) {}
            CODE;

        $function = PhpCodeParser::getFromString($code, [], ParserOptions::astOnly())->getFunctions()['foo'];

        static::assertSame(
            ['prefer-ref' => ['@prefer-ref $a', '@prefer-ref $b'], 'alias' => ['@alias bar']],
            $function->tagsByName
        );
        static::assertSame(['prefer-ref' => '@prefer-ref $b', 'alias' => '@alias bar'], $function->tagNames);
    }

    public function testEarlierDeclarationsAreKept(): void
    {
        $code = <<<'CODE'
            <?php
            const A = 1;
            const A = 2;
            define('B', 1);
            define('B', 2);
            if (PHP_VERSION_ID < 80000) {
                function f(int $a) {}
            } elseif (PHP_VERSION_ID < 80100) {
                function f(string $a) {}
            } else {
                function f(bool $a) {}
            }
            function once() {}

            class C {
                const X = 1;
                public function m(int $a) {}
                public function once() {}
                public function m(string $a) {}
                public function m(bool $a) {}
                const X = 2;
            }
            class C { const X = 3; public function m(float $a) {} }
            interface I { const X = 1; public function m(int $a); public function m(bool $a); }
            interface I { const X = 2; }
            trait T { const X = 1; public function m(int $a) {} public function m(bool $a) {} }
            trait T { const X = 2; }
            enum E { const X = 1; public function m(int $a) {} public function m(bool $a) {} }
            enum E { const X = 2; }
            new class { const X = 1; const X = 2; };
            CODE;

        $container = PhpCodeParser::getFromString($code, [], ParserOptions::astOnly());

        static::assertSame([1, 2], self::readDeclarations($container->getConstants()['A'], 'value'));
        static::assertSame([1, 2], self::readDeclarations($container->getConstants()['B'], 'value'));
        static::assertSame(['int', 'string', 'bool'], self::readParameterTypes($container->getFunctions()['f']));
        static::assertSame([], $container->getFunctions()['once']->earlierDeclarations);

        $class = $container->getClasses()['C'];
        static::assertCount(1, $class->earlierDeclarations);
        static::assertSame(['float'], self::readParameterTypes($class->methods['m']));
        static::assertSame([3], self::readDeclarations($class->constants['X'], 'value'));

        $earlierClass = $class->earlierDeclarations[0];
        static::assertSame([], $earlierClass->earlierDeclarations);
        static::assertSame(['m', 'once'], \array_keys($earlierClass->methods));
        static::assertSame(['int', 'string', 'bool'], self::readParameterTypes($earlierClass->methods['m']));
        static::assertSame([], $earlierClass->methods['once']->earlierDeclarations);
        static::assertSame([1, 2], self::readDeclarations($earlierClass->constants['X'], 'value'));

        foreach ([$container->getInterfaces()['I'], $container->getTraits()['T'], $container->getEnums()['E']] as $classLike) {
            static::assertCount(1, $classLike->earlierDeclarations);
            static::assertSame([2], self::readDeclarations($classLike->constants['X'], 'value'));
            $earlier = $classLike->earlierDeclarations[0];
            static::assertSame(['int', 'bool'], self::readParameterTypes($earlier->methods['m']));
            static::assertSame([1], self::readDeclarations($earlier->constants['X'], 'value'));
        }

        $anonymousClasses = \array_filter($container->getClasses(), static fn (BasePHPClass $class): bool => $class->name === '');
        static::assertCount(1, $anonymousClasses);
        static::assertSame([1, 2], self::readDeclarations(\reset($anonymousClasses)->constants['X'], 'value'));
    }

    public function testReflectionIsNotAnotherDeclaration(): void
    {
        // The parent class is read through reflection before its file is parsed.
        $directory = self::createDirectory([
            '1.php' => '<?php class DeclaredOnceChild extends DeclaredOnceParent implements DeclaredOnceInterface { const X = 1; public function m() {} }',
            '2.php' => '<?php class DeclaredOnceParent { const X = 1; public function m() {} }',
            '3.php' => '<?php interface DeclaredOnceInterface { const Y = 1; public function m(); }',
        ]);

        try {
            foreach (['3', '2', '1'] as $file) {
                require $directory . '/' . $file . '.php';
            }

            $container = PhpCodeParser::getPhpFiles($directory);

            static::assertSame(['DeclaredOnceChild', 'DeclaredOnceParent'], self::sort(\array_keys($container->getClasses())));
            foreach ([...$container->getClasses(), ...$container->getInterfaces()] as $class) {
                foreach ([$class, ...$class->methods, ...$class->constants] as $element) {
                    static::assertSame([], $element->earlierDeclarations, $class->name . '::' . $element->name);
                }
            }
        } finally {
            self::removeDirectory($directory);
        }
    }

    public function testEarlierDeclarationsOfSeveralFiles(): void
    {
        $files = [];
        for ($i = 0; $i < 40; ++$i) {
            $files[\sprintf('%02d.php', $i)] = \sprintf(
                '<?php const A = %1$d; function f($a = %1$d) {} function f($a = %1$d + 100) {} %2$s'
                . ' class C { public function m($a = %1$d) {} public function m($a = %1$d + 100) {} } interface I%1$d {}',
                $i,
                \str_repeat('/* filler */', 40 - $i)
            );
        }
        $directory = self::createDirectory($files);

        try {
            $expected = [];
            for ($i = 0; $i < 40; ++$i) {
                \array_push($expected, $i . '', $i . ' + 100');
            }

            foreach ([ParserOptions::astOnly(), ParserOptions::astOnlyParallel()] as $options) {
                $container = PhpCodeParser::getPhpFiles($directory, options: $options);
                $function = $container->getFunctions()['f'];
                $class = $container->getClasses()['C'];

                static::assertSame($expected, \array_map(
                    static fn (BasePHPElement $element): ?string => $element->parameters['a']->defaultValueSource,
                    [...$function->earlierDeclarations, $function]
                ));
                static::assertSame(\range(0, 39), self::readDeclarations($container->getConstants()['A'], 'value'));
                static::assertCount(39, $class->earlierDeclarations);
                static::assertSame([], $container->getInterfaces()['I1']->earlierDeclarations);

                foreach ([...$class->earlierDeclarations, $class] as $i => $declaration) {
                    $file = \realpath($directory) . \sprintf('/%02d.php', $i);
                    $method = $declaration->methods['m'];
                    static::assertSame($i . ' + 100', $method->parameters['a']->defaultValueSource);
                    static::assertCount(1, $method->earlierDeclarations);

                    $earlierMethod = $method->earlierDeclarations[0];
                    static::assertSame((string) $i, $earlierMethod->parameters['a']->defaultValueSource);
                    foreach ([$declaration, $method, $earlierMethod, $earlierMethod->parameters['a']] as $element) {
                        static::assertSame($file, $element->file);
                        static::assertSame($container, $element->parserContainer);
                    }
                }
            }
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * PHP itself says which methods a class has and where they are declared.
     */
    public function testMethodsWithInheritedAreTheOnesOfPhp(): void
    {
        $code = <<<'CODE'
            <?php
            namespace InheritedMethodsFixture;

            interface RootInterface { public function root(); }
            interface LeftInterface extends RootInterface { public function left(); }
            interface RightInterface extends RootInterface { public static function right(); }
            interface BothInterface extends LeftInterface, RightInterface {}

            trait Inner {
                private function inner() {}
                public function shared() {}
            }
            trait Outer {
                use Inner { inner as protected innerAlias; }
                public static function outer() {}
                abstract public function fromParent();
                abstract public function required();
            }
            trait Other {
                public function shared() {}
                public function outer() {}
                public function Mixed_Case() {}
                protected function hidden() {}
            }

            class Base {
                private function secret() {}
                protected function visible() {}
                public function fromParent() {}
                public function overridden() {}
                public function outer() {}
            }
            abstract class Middle extends Base implements BothInterface {
                use Outer, Other {
                    Outer::shared insteadof Other;
                    Other::outer insteadof Outer;
                    Other::shared as protected otherShared;
                    Mixed_Case as mixedAlias;
                    hidden as public;
                    Outer::outer as private staticOuter;
                }
                public function OVERRIDDEN() {}
                public function required() {}
            }
            abstract class Leaf extends Middle implements RootInterface {
                use Other { Other::hidden as public; }
                public function mixed_case() {}
                public function left() {}
            }
            enum Suit implements BothInterface {
                use Other;
                case Hearts;
                public function root() {}
                public function left() {}
                public static function right() {}
            }
            CODE;
        eval(\substr($code, 5));

        $astOnly = PhpCodeParser::getFromString($code, [], ParserOptions::astOnly());
        $classLikes = self::getClassLikes($astOnly);
        static::assertCount(11, $classLikes);

        foreach ($classLikes as $name => $classLike) {
            $expected = [];
            foreach ((new \ReflectionClass($name))->getMethods() as $method) {
                // "cases()" of an enum is written nowhere
                if (!$method->isInternal()) {
                    // the source of an interface does not say "abstract"
                    $modifiers = $method->getModifiers() & ~($method->getDeclaringClass()->isInterface() ? \ReflectionMethod::IS_ABSTRACT : 0);
                    $expected[$method->getName()] = [$method->getStartLine(), \implode(' ', \Reflection::getModifierNames($modifiers))];
                }
            }

            $actual = [];
            foreach ($classLike->getMethodsWithInherited() as $key => $method) {
                static::assertSame($key, $method->name);
                $actual[$key] = [$method->line, self::readModifiers($method)];
            }

            \ksort($expected);
            \ksort($actual);
            static::assertNotSame([], $expected);
            static::assertSame($expected, $actual, $name);
        }

        // Adapted copies must not change the model of the trait.
        $trait = $classLikes['InheritedMethodsFixture\Other'];
        static::assertSame(['shared', 'outer', 'Mixed_Case', 'hidden'], \array_keys($trait->methods));
        static::assertSame('hidden', $trait->methods['hidden']->name);
        static::assertSame('protected', $trait->methods['hidden']->access);

        // Reflection has everything already.
        foreach (self::getClassLikes(PhpCodeParser::getFromString($code)) as $name => $classLike) {
            static::assertSame(
                self::sort(\array_keys($classLikes[$name]->getMethodsWithInherited())),
                self::sort(\array_keys(\array_filter(
                    $classLike->getMethodsWithInherited(),
                    static fn (PHPMethod $method): bool => $method->line !== null
                ))),
                $name
            );
        }
    }

    public function testMethodsWithInheritedSurvivesIncompleteAndCyclicCode(): void
    {
        $code = <<<'CODE'
            <?php
            class A extends B implements MissingInterface { use MissingTrait, T; public function a() {} }
            class B extends A { public function b() {} }
            class Missing extends MissingClass { public function m() {} }
            trait T { use T, U; public function t() {} }
            trait U { use T; public function u() {} }
            interface I extends J { public function i(); }
            interface J extends I { public function j(); }
            CODE;

        $names = [];
        foreach (self::getClassLikes(PhpCodeParser::getFromString($code, [], ParserOptions::astOnly())) as $name => $classLike) {
            $names[$name] = self::sort(\array_keys($classLike->getMethodsWithInherited()));
        }

        static::assertSame(['a', 'b', 't', 'u'], $names['A']);
        static::assertSame(['a', 'b', 't', 'u'], $names['B']);
        static::assertSame(['m'], $names['Missing']);
        static::assertSame(['t', 'u'], $names['T']);
        static::assertSame(['t', 'u'], $names['U']);
        static::assertSame(['i', 'j'], $names['I']);
        static::assertSame(['i', 'j'], $names['J']);
    }

    /**
     * @return array<string, BasePHPClass>
     */
    private static function getClassLikes(ParserContainer $container): array
    {
        return [...$container->getClasses(), ...$container->getInterfaces(), ...$container->getTraits(), ...$container->getEnums()];
    }

    private static function readModifiers(PHPMethod $method): string
    {
        return \implode(' ', \array_filter([
            $method->is_abstract ? 'abstract' : '',
            $method->is_final ? 'final' : '',
            $method->access,
            $method->is_static ? 'static' : '',
        ]));
    }

    /**
     * @param array<string, \voku\SimplePhpParser\Model\PHPParameter> $parameters
     *
     * @return array<string, array{bool, null|string}>
     */
    private static function readDefaults(array $parameters): array
    {
        return \array_map(static fn ($parameter): array => [$parameter->hasDefaultValue, $parameter->defaultValueSource], $parameters);
    }

    /**
     * @return list<mixed>
     */
    private static function readDeclarations(BasePHPElement $element, string $property): array
    {
        return \array_map(static fn (BasePHPElement $element): mixed => $element->{$property}, [...$element->earlierDeclarations, $element]);
    }

    /**
     * @return list<null|string>
     */
    private static function readParameterTypes(BasePHPElement $element): array
    {
        return \array_map(static fn (array $parameters): ?string => $parameters['a']->type, self::readDeclarations($element, 'parameters'));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sort(array $names): array
    {
        \sort($names);

        return $names;
    }

    /**
     * @param array<string, string> $files
     */
    private static function createDirectory(array $files): string
    {
        $directory = \sys_get_temp_dir() . '/simple-php-code-parser-declarations-' . \bin2hex(\random_bytes(8));
        static::assertTrue(\mkdir($directory));
        foreach ($files as $name => $content) {
            \file_put_contents($directory . '/' . $name, $content);
        }

        return $directory;
    }

    private static function removeDirectory(string $directory): void
    {
        \array_map(\unlink(...), (array) \glob($directory . '/*.php'));
        \rmdir($directory);
    }
}
