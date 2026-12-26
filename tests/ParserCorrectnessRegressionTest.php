<?php

declare(strict_types=1);

namespace voku\tests;

use PHPUnit\Framework\TestCase;
use voku\SimplePhpParser\Parsers\Helper\ParserContainer;
use voku\SimplePhpParser\Parsers\Helper\ParserOptions;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * @internal
 */
final class ParserCorrectnessRegressionTest extends TestCase
{
    public function testAllPropertyTagKindsAreKept(): void
    {
        foreach (['class' => 'getClasses', 'trait' => 'getTraits'] as $kind => $getter) {
            $models = $this->parse("<?php
                /**
                 * @property int \$a
                 * @property-read int \$b
                 * @property-write int \$c
                 */
                {$kind} Tagged {}")->{$getter}();

            static::assertSame(['a', 'b', 'c'], \array_keys($models['Tagged']->properties), $kind);
        }
    }

    public function testPsalmAndPhpstanParamTagsAreBothRead(): void
    {
        $method = $this->parse('<?php class A {
            /**
             * @psalm-param list<int> $a
             * @phpstan-param list<string> $b
             */
            function f($a, $b) {}
        }')->getClass('A')?->methods['f'];

        static::assertSame('list<int>', $method?->parameters['a']->typeFromPhpDocExtended);
        static::assertSame('list<string>', $method->parameters['b']->typeFromPhpDocExtended);
    }

    public function testThrowsAreNotRepeatedByReflectionEnrichment(): void
    {
        $method = PhpCodeParser::getFromFile(__FILE__)->getClass(self::class)?->methods['throwing'];

        static::assertSame(['RuntimeException', 'LogicException'], $method?->throws);
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     */
    public function throwing(): void
    {
    }

    public function testAnonymousClassesKeepTheirConstantsAndStableKeys(): void
    {
        $source = '<?php $x = new class { const A = 1; }; $y = new class { const B = 2; }; $z = new class { const B = 2; };';
        $classes = $this->parse($source)->getClasses();

        static::assertSame(
            [['A'], ['B'], ['B']],
            \array_map(static fn ($class): array => \array_keys($class->constants), \array_values($classes))
        );
        static::assertSame(\array_keys($classes), \array_keys($this->parse($source)->getClasses()));
    }

    public function testRecoveredSyntaxErrorsAreReportedAndModelsAreKept(): void
    {
        $container = $this->parse('<?php class Broken { function a() { $x = ; } function b() {} }');

        static::assertCount(1, $container->getParseErrors());
        static::assertSame(['a', 'b'], \array_keys($container->getClasses()['Broken']->methods));
    }

    public function testConstantValuesAreNeverAstNodes(): void
    {
        $constants = $this->parse('<?php
            const SUM = 1 + 2;
            const LIST_ = [1, 2];
            const NOT = !true;
            const INVERTED = ~1;
            const UNKNOWN = 1 + SOME_UNDEFINED_CONSTANT;
            define("NEGATIVE", -1);
            define("MAP", ["a" => -1]);
            define("CALL", foo());
            DEFINE("FLAG", true);
            const LIMIT = PHP_INT_MAX;
        ')->getConstants();

        static::assertSame(
            [
                'SUM'      => 3,
                'LIST_'    => [1, 2],
                'NOT'      => false,
                'INVERTED' => ~1,
                'UNKNOWN'  => null,
                'NEGATIVE' => -1,
                'MAP'      => ['a' => -1],
                'FLAG'     => true,
                'LIMIT'    => \PHP_INT_MAX,
            ],
            \array_diff_key(\array_map(static fn ($constant) => $constant->value, $constants), ['CALL' => true])
        );
        static::assertIsNotObject($constants['CALL']->value);
        static::assertSame('array', $constants['MAP']->type);
    }

    public function testConstantExpressionDefaults(): void
    {
        $class = $this->parse('<?php class A {
            public $property = -1;
            function f($a = -1, $b = [1, -2], $c = ["k" => ["n" => 1.5]], $d = "a" . "b", $e = -self::X, $f = (FOO)::BAR) {}
        }')->getClass('A');

        static::assertNotNull($class);
        static::assertSame(-1, $class->properties['property']->defaultValue);
        static::assertSame('int', $class->properties['property']->typeFromDefaultValue);
        static::assertSame(
            ['a' => -1, 'b' => [1, -2], 'c' => ['k' => ['n' => 1.5]], 'd' => 'ab', 'e' => null, 'f' => null],
            \array_map(static fn ($parameter) => $parameter->defaultValue, $class->methods['f']->parameters)
        );
    }

    public function testArrayAppendAfterLargestKeyIsUnresolved(): void
    {
        $class = $this->parse('<?php class A { public $p = [' . \PHP_INT_MAX . ' => 1, 2]; public $q = 1; }')->getClass('A');

        static::assertNull($class?->properties['p']->defaultValue);
        static::assertSame(1, $class->properties['q']->defaultValue);
    }

    public function testAstOnlyDoesNotReadConstantsOfTheHostProcess(): void
    {
        $name = 'HOST_CONSTANT_' . \bin2hex(\random_bytes(6));
        \define($name, 'host-value');

        $source = "<?php const A = [{$name}, E_ALL]; const B = 'x' . {$name}; const C = {$name};";
        $constants = \array_map(static fn ($constant) => $constant->value, $this->parse($source)->getConstants());

        static::assertStringNotContainsString('host-value', \json_encode($constants, \JSON_THROW_ON_ERROR));
        static::assertSame(\E_ALL, $constants['A'][1]);
        static::assertSame('host-value', PhpCodeParser::getFromString($source)->getConstants()['C']->value);
    }

    public function testEnumCasesWithConstantExpressions(): void
    {
        $enum = $this->parse('<?php enum E: int { case A = -1; case B = 1 << 3; }')->getEnum('E');

        static::assertSame(['A' => -1, 'B' => 8], $enum?->cases);
    }

    public function testAstOnlyDefaultsDoNotAutoload(): void
    {
        $requested = [];
        $loader = static function (string $class) use (&$requested): void {
            $requested[] = $class;
        };

        \spl_autoload_register($loader, true, true);
        try {
            $this->parse('<?php
                class A { public $a = NotLoaded::X; const B = [NotLoaded::X]; }
                enum E: int { case C = NotLoaded::X; }
                define("D", NotLoaded::X);
            ');
        } finally {
            \spl_autoload_unregister($loader);
        }

        static::assertNotContains('NotLoaded', $requested);
    }

    public function testUnusualDefineCallsDoNotAbortParsing(): void
    {
        $constants = $this->parse('<?php define(); define("ONE"); define(...$args); define(...); DEFINE("OK", 1);')->getConstants();

        static::assertSame(['OK'], \array_keys($constants));
    }

    public function testDefineIgnoresTheNamespaceItIsCalledIn(): void
    {
        $constants = $this->parse('<?php namespace N;
            const DIRECT = "const";
            define("DIRECT", "define");
            if (define("CONDITION", 1)) { define("NESTED", 1); }
            defined("X") || define("X", 1);
            define("Other\\QUALIFIED", 1);
        ')->getConstants();

        static::assertSame(
            ['\N\DIRECT', 'DIRECT', 'CONDITION', 'NESTED', 'X', 'Other\QUALIFIED'],
            \array_keys($constants)
        );
        static::assertSame('const', $constants['\N\DIRECT']->value);
        static::assertSame('define', $constants['DIRECT']->value);
    }

    public function testParseErrorsNameTheFileAndLineOfTheSource(): void
    {
        $directory = \sys_get_temp_dir() . '/spcp-errors-' . \bin2hex(\random_bytes(6));
        \mkdir($directory);
        // Enough files for several workers.
        $expected = [];
        for ($i = 10; $i < 20; ++$i) {
            \file_put_contents("{$directory}/f{$i}.php", "<?php\n\n\$a = ;\n");
            $expected[] = "{$directory}/f{$i}.php:3 | Syntax error, unexpected ';' on line 3";
        }
        \file_put_contents("{$directory}/f20.php", "<?php\nuse A\\X;\nuse B\\X;\n");
        $expected[] = "{$directory}/f20.php:3 | Cannot use B\\X as X because the name is already in use on line 3";

        try {
            $single = PhpCodeParser::getFromFile("{$directory}/f10.php")->getParseErrors();
            $sequential = PhpCodeParser::getFromDirectory($directory, options: ParserOptions::astOnly())->getParseErrors();
            $parallel = PhpCodeParser::getFromDirectory($directory, options: ParserOptions::astOnlyParallel())->getParseErrors();
        } finally {
            \array_map('unlink', \glob($directory . '/*.php') ?: []);
            \rmdir($directory);
        }

        static::assertSame([$expected[0]], $single);
        \sort($sequential);
        static::assertSame($expected, $sequential);
        \sort($parallel);
        static::assertSame($expected, $parallel);

        static::assertSame(
            ["?:3 | Syntax error, unexpected ';' on line 3"],
            $this->parse("<?php\n\n\$a = ;\n")->getParseErrors()
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/^Syntax error, unexpected \';\' on line 3$/D');
        PhpCodeParser::getAstFromString("<?php\n\n\$a = ;\n");
    }

    public function testSiblingDirectoryWithSamePrefixIsOutsideOfTheParsedPath(): void
    {
        $suffix = \bin2hex(\random_bytes(6));
        $root = \sys_get_temp_dir() . '/spcp-scope-' . $suffix;
        $parent = 'ScopeParent' . $suffix;
        $child = 'ScopeChild' . $suffix;
        $files = [
            "{$root}/lib2/{$parent}.php" => "<?php class {$parent} { function inherited() {} }",
            "{$root}/lib/{$child}.php"   => "<?php class {$child} extends {$parent} { function own() {} }",
        ];
        foreach ($files as $file => $content) {
            \mkdir(\dirname($file), 0777, true);
            \file_put_contents($file, $content);
            // Parent first: both classes have to exist for reflection.
            require_once $file;
        }

        try {
            $classes = PhpCodeParser::getFromDirectory("{$root}/lib")->getClasses();
        } finally {
            foreach (\array_keys($files) as $file) {
                \unlink($file);
                \rmdir(\dirname($file));
            }
            \rmdir($root);
        }

        static::assertSame([$child], \array_keys($classes));
        static::assertSame(['own'], \array_keys($classes[$child]->methods));
    }

    public function testParallelRunResolvesDuplicatesAndErrorsLikeSequentialRun(): void
    {
        $directory = \sys_get_temp_dir() . '/spcp-duplicates-' . \bin2hex(\random_bytes(6));
        \mkdir($directory);
        for ($i = 0; $i < 24; ++$i) {
            // Different sizes spread neighbouring files over all workers.
            $padding = \str_repeat(' ', ($i * 7) % 24);
            \file_put_contents(
                "{$directory}/f{$i}.php",
                "<?php {$padding} class Only{$i} {} class Duplicate { public \$p{$i}; } \$a = new class { public \$q{$i}; }; \$e{$i} = ;"
            );
        }

        try {
            $sequential = PhpCodeParser::getFromDirectory($directory, options: ParserOptions::astOnly());
            $parallel = PhpCodeParser::getFromDirectory($directory, options: ParserOptions::astOnlyParallel());
        } finally {
            \array_map('unlink', \glob($directory . '/*.php') ?: []);
            \rmdir($directory);
        }

        static::assertSame(
            \array_keys($sequential->getClass('Duplicate')->properties ?? []),
            \array_keys($parallel->getClass('Duplicate')->properties ?? [])
        );
        static::assertCount(24, $sequential->getParseErrors());
        static::assertSame($sequential->getParseErrors(), $parallel->getParseErrors());
        static::assertSame(\array_keys($sequential->getClasses()), \array_keys($parallel->getClasses()));
    }

    public function testDirectoryIsParsedInPathOrderAndNotInFilesystemOrder(): void
    {
        $directory = \sys_get_temp_dir() . '/spcp-order-' . \bin2hex(\random_bytes(6));
        \mkdir($directory);
        $expected = [];
        for ($i = 10; $i < 34; ++$i) {
            $expected[] = "Only{$i}";
        }
        // Neither the creation order nor its reverse is the path order.
        foreach ([...\array_slice($expected, 12), ...\array_slice($expected, 0, 12)] as $name) {
            \file_put_contents("{$directory}/{$name}.php", "<?php class {$name} {} function duplicate(): {$name} {}");
        }

        try {
            $results = [
                PhpCodeParser::getFromDirectory($directory, options: ParserOptions::astOnly()),
                PhpCodeParser::getFromDirectory($directory, options: ParserOptions::astOnlyParallel()),
            ];
        } finally {
            \array_map('unlink', \glob($directory . '/*.php') ?: []);
            \rmdir($directory);
        }

        foreach ($results as $result) {
            static::assertSame($expected, \array_keys($result->getClasses()));
            // The last declaration wins, so the order of the files decides which one that is.
            static::assertSame('\Only33', $result->getFunctions()['duplicate']->returnType);
        }
    }

    public function testPromotedPropertiesComeFromTheLastConstructorDeclaration(): void
    {
        $class = $this->parse(
            '<?php class A {'
            . ' public function __construct(public int $value, public int $old) {}'
            . ' public function __CONSTRUCT(public string $value) {}'
            . ' }'
        )->getClass('A');

        static::assertNotNull($class);
        static::assertSame(['value'], \array_keys($class->properties));
        static::assertSame('string', $class->properties['value']->type);
    }

    /**
     * Stubs declare a method once per supported PHP version or build option.
     *
     * @dataProvider provideClassLikesWithDuplicateMethods
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideClassLikesWithDuplicateMethods')]
    public function testLastDeclarationOfADuplicateMethodWins(string $declaration, string $getter): void
    {
        $container = $this->parse(
            "<?php {$declaration} {"
            . ' /** @param int $old */ #[Old] public function m(int $a, $old = null): int {}'
            . ' public function other() {}'
            . ' #[Current] public function m(string $a, ?array $new = null): string {}'
            . ' }'
        );

        $methods = \array_values($container->{$getter}())[0]->methods;
        static::assertSame(['m', 'other'], \array_keys($methods));

        $method = $methods['m'];
        static::assertSame('string', $method->returnType);
        static::assertSame(['a', 'new'], \array_keys($method->parameters));
        static::assertSame('string', $method->parameters['a']->type);
        static::assertSame('null|array', $method->parameters['new']->type);
        static::assertSame(['Current'], \array_column($method->attributes, 'name'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideClassLikesWithDuplicateMethods(): iterable
    {
        yield 'class' => ['abstract class DuplicateMethodClass', 'getClasses'];
        yield 'interface' => ['interface DuplicateMethodInterface', 'getInterfaces'];
        yield 'trait' => ['trait DuplicateMethodTrait', 'getTraits'];
        yield 'enum' => ['enum DuplicateMethodEnum', 'getEnums'];
    }

    /**
     * Cyclic ASTs would pile up here until the garbage collector runs.
     */
    public function testModelExtractionReleasesAstAndTokens(): void
    {
        $source = '<?php namespace N; use A\B; const C = 1; define("D", 2);'
            . ' /** @return B */ function f() {} class X { const Y = 1; /** @var B */ public $p; function m() { return new class { const Z = 1; }; } }';
        $this->parse($source);

        \gc_collect_cycles();
        $gcWasEnabled = \gc_enabled();
        \gc_disable();
        try {
            $before = \memory_get_usage();
            // Neither the AST nor the tokens of the shared parser may survive.
            $container = $this->parse($source . ' function big() { ' . \str_repeat('$a = $b + 1;', 5000) . ' }');
            $retained = \memory_get_usage() - $before;
        } finally {
            if ($gcWasEnabled) {
                \gc_enable();
            }
        }

        static::assertArrayHasKey('N\big', $container->getFunctions());
        static::assertLessThan(2_000_000, $retained);
    }

    private function parse(string $source): ParserContainer
    {
        return PhpCodeParser::getFromString($source, options: ParserOptions::astOnly());
    }
}
