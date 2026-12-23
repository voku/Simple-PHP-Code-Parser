<?php

declare(strict_types=1);

namespace voku\tests;

use PHPUnit\Framework\TestCase;
use voku\SimplePhpParser\Parsers\Helper\ParserContainer;
use voku\SimplePhpParser\Parsers\Helper\ParserOptions;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * A constant that refers to something else has the value of its target or no value,
 * but never the name of its target. No file may abort the parse of the others.
 *
 * @internal
 */
final class ConstantReferenceTest extends TestCase
{
    public function testAstOnlyLeavesReferencesUnresolvedInsteadOfReturningTheirName(): void
    {
        $container = $this->parse('<?php
            enum Suit: string { case Hearts = "H"; const DEFAULT = self::Hearts; }
            interface Limits { const MAX = Other::MAX; }
            class Demo {
                const LITERAL = "literal";
                const OWN = self::LITERAL;
                const OTHER = Other::VALUE;
                const CASE_ = Suit::Hearts;
                const CASE_VALUE = Suit::Hearts->value;
                const CASE_NAME = Suit::Hearts?->name;
                const INHERITED = parent::VALUE;
                const GLOBAL_ = SOME_UNDEFINED_CONSTANT;
                const MAGIC = __CLASS__;
                const NOTHING = null;
                const int TYPED = Other::VALUE;
            }
            const TOP = Other::VALUE;
            define("CALL", foo());
            define("DEFINED", Other::VALUE);
        ');

        static::assertSame([], $container->getParseErrors());

        $constants = $container->getClass('Demo')->constants ?? [];
        static::assertSame('literal', $constants['LITERAL']->value);
        static::assertSame('string', $constants['LITERAL']->type);

        // A constant that is null has a known type, one without a known value has none.
        static::assertNull($constants['NOTHING']->value);
        static::assertSame('null', $constants['NOTHING']->type);
        static::assertNull($constants['TYPED']->value);
        static::assertSame('int', $constants['TYPED']->type);

        unset($constants['LITERAL'], $constants['NOTHING'], $constants['TYPED']);
        $constants += $container->getConstants();
        $constants['ENUM'] = $container->getEnum('Suit')?->constants['DEFAULT'];
        $constants['INTERFACE'] = $container->getInterface('Limits')?->constants['MAX'];

        static::assertCount(13, $constants);
        foreach ($constants as $name => $constant) {
            static::assertNull($constant?->value, $name);
            static::assertNull($constant?->type, $name);
        }
    }

    public function testClassNamesAreResolvedLikeInPropertyDefaults(): void
    {
        $class = $this->parse('<?php
            namespace N;
            use Vendor\Imported as Alias;
            class Demo {
                const OWN = self::class;
                const OTHER = Other::class;
                const ALIAS = Alias::CLASS;
                const NESTED = [Alias::class => self::class];
                const PARENT_ = parent::class;
                public $own = self::class;
                public $other = Other::class;
                public $alias = Alias::CLASS;
                public $nested = [Alias::class => self::class];
                public $parent = parent::class;
            }
        ')->getClass('N\Demo');

        $expected = ['\N\Demo', '\N\Other', '\Vendor\Imported', ['\Vendor\Imported' => '\N\Demo'], null];

        static::assertNotNull($class);
        static::assertSame($expected, \array_values(\array_map(static fn ($constant) => $constant->value, $class->constants)));
        static::assertSame($expected, \array_values(\array_map(static fn ($property) => $property->defaultValue, $class->properties)));
        static::assertSame('string', $class->constants['OWN']->type);
    }

    public function testSelfInATraitIsTheUnknownUsingClass(): void
    {
        $trait = $this->parse('<?php trait T { const A = self::class; }')->getTrait('T');

        static::assertNotNull($trait);
        static::assertNull($trait->constants['A']->value);
    }

    public function testReflectionEnrichmentReadsTheRealValues(): void
    {
        $namespace = 'ConstantReference' . \bin2hex(\random_bytes(6));
        // PHP 8.1 has no properties of enum cases in constant expressions.
        $enumProperties = \PHP_VERSION_ID < 80200 ? '' : '
            const CASE_VALUE = Status::Active->value;
            const CASE_NAME = Status::Active?->name;
        ';
        $source = "namespace {$namespace};
            enum Status: string { case Active = 'active'; }
            interface Limits { const MAX = 7; const NEXT = self::MAX + 1; }
            class Owner { private const SECRET = 'secret'; const OPEN = 'open'; }
            class Demo extends Owner {
                const LITERAL = 'literal';
                const OWN = self::LITERAL;
                const OTHER = Owner::OPEN;
                const LIMIT = Limits::MAX;
                const INHERITED = parent::OPEN;
                {$enumProperties}
                const CASE_ = Status::Active;
            }
        ";
        $file = \sys_get_temp_dir() . "/{$namespace}.php";
        \file_put_contents($file, '<?php ' . $source);
        try {
            require_once $file;
            $container = PhpCodeParser::getFromFile($file);
        } finally {
            \unlink($file);
        }
        static::assertSame([], $container->getParseErrors());

        // The source can be newer than the loaded class.
        $newer = PhpCodeParser::getFromString("<?php namespace {$namespace}; class Demo { const ADDED = parent::OPEN; }");
        static::assertNull($newer->getClass($namespace . '\Demo')->constants['ADDED']->value ?? null);

        $values = \array_map(
            static fn ($constant): array => [$constant->value, $constant->type],
            $container->getClass($namespace . '\Demo')->constants ?? []
        );
        static::assertSame([\constant($namespace . '\Status::Active'), 'object'], $values['CASE_']);
        unset($values['CASE_'], $values['OPEN'], $values['SECRET']);

        $expected = [
            'LITERAL'   => ['literal', 'string'],
            'OWN'       => ['literal', 'string'],
            'OTHER'     => ['open', 'string'],
            'LIMIT'     => [7, 'int'],
            'INHERITED' => ['open', 'string'],
        ];
        if ($enumProperties !== '') {
            $expected += ['CASE_VALUE' => ['active', 'string'], 'CASE_NAME' => ['Active', 'string']];
        }
        static::assertSame($expected, $values);
        static::assertSame(8, $container->getInterface($namespace . '\Limits')?->constants['NEXT']->value);
    }

    public function testASourceNewerThanTheLoadedClassKeepsMatchingValuesAndTypes(): void
    {
        $model = PhpCodeParser::getFromString(
            '<?php namespace voku\tests; class LoadedConstantReferences {
                public static $property = [Missing::KEY => 2];
                public function method($parameter = [Missing::KEY => 2]) {}
            }'
        )->getClass(LoadedConstantReferences::class);

        $property = $model?->properties['property'];
        $parameter = $model?->methods['method']->parameters['parameter'];
        static::assertSame([1, 'int'], [$property?->defaultValue, $property?->typeFromDefaultValue]);
        static::assertSame([1, 'int'], [$parameter?->defaultValue, $parameter?->typeFromDefaultValue]);
    }

    public function testAPrivateConstantOfAParentIsNotInherited(): void
    {
        // The parent class is loaded, see below, but the class itself is not.
        $constants = PhpCodeParser::getFromString(
            '<?php namespace voku\tests;
            class LoadedConstantReferences {
                protected const PROTECTED = "";
                private const PRIVATE = "";
            }
            class NotLoadedConstantReferences extends LoadedConstantReferences {
                const OF_PROTECTED = self::PROTECTED;
                const OF_PRIVATE = self::PRIVATE;
            }'
        )->getClass('voku\tests\NotLoadedConstantReferences')->constants ?? [];

        static::assertSame('protected', $constants['OF_PROTECTED']->value);
        static::assertNull($constants['OF_PRIVATE']->value);
        static::assertNull($constants['OF_PRIVATE']->type);
    }

    public function testUnresolvedArrayElementsAreNull(): void
    {
        $class = $this->parse('<?php class Demo {
            const LIST_ = [Missing::X, ["nested" => Missing::Y], 1];
            public $property = [Missing::X, 2];
            function method($parameter = [Missing::X, 3]) {}
        }')->getClass('Demo');

        static::assertNotNull($class);
        static::assertSame([null, ['nested' => null], 1], $class->constants['LIST_']->value);
        static::assertSame([null, 2], $class->properties['property']->defaultValue);
        static::assertSame([null, 3], $class->methods['method']->parameters['parameter']->defaultValue);
    }

    public function testReferencesDoNotLoadTheClassTheyAreIn(): void
    {
        $requested = [];
        $loader = static function (string $class) use (&$requested): void {
            $requested[] = $class;
        };

        // The syntax is newer than the running PHP, for which reason the class is not loaded.
        $newerSyntax = match (true) {
            \PHP_VERSION_ID < 80300 => 'const int TYPED = 1;',
            // php-parser 4 does not know asymmetric visibility.
            \PHP_VERSION_ID < 80400 && \method_exists(\PhpParser\Node\Stmt\Property::class, 'isPrivateSet') => 'public private(set) int $asymmetric = 1;',
            default => null,
        };
        if ($newerSyntax === null) {
            static::markTestSkipped('This PHP version can load every class php-parser knows.');
        }

        \spl_autoload_register($loader, true, true);
        try {
            PhpCodeParser::getFromString("<?php class NewerSyntax {
                {$newerSyntax}
                const A = 1;
                const B = self::A;
                const C = NewerSyntax::A;
                public \$property = self::A;
                function method(\$parameter = newersyntax::A, \$other = OtherClass::A) {}
            }");
        } finally {
            \spl_autoload_unregister($loader);
        }

        static::assertNotContains('newersyntax', \array_map('strtolower', $requested));
        static::assertContains('OtherClass', $requested);
    }

    public function testConstantsOfAnUnreadableClassAreNotAddedToAnotherClassOfThatName(): void
    {
        foreach (['class', 'interface', 'trait', 'enum'] as $type) {
            $container = $this->parse("<?php
                if (X) {
                    {$type} Twice { const ORIGINAL = 1; const BOTH = 1; }
                } else {
                    #[Attr(...)]
                    {$type} Twice { const FOREIGN = 2; const BOTH = 2; }
                }
            ");
            $model = $container->getClass('Twice')
                ?? $container->getInterface('Twice')
                ?? $container->getTrait('Twice')
                ?? $container->getEnum('Twice');

            static::assertCount(1, $container->getParseErrors(), $type);
            static::assertSame(
                ['ORIGINAL' => 1, 'BOTH' => 1],
                \array_map(static fn ($constant) => $constant->value, $model->constants ?? []),
                $type
            );
        }
    }

    public function testAFailingAutoloaderLeavesTheValueUnresolved(): void
    {
        $loader = static function (string $class): void {
            if ($class === 'NotLoadable') {
                throw new \RuntimeException('broken autoloader');
            }
        };

        \spl_autoload_register($loader, true, true);
        try {
            $container = PhpCodeParser::getFromString('<?php const A = NotLoadable::X; const B = 1;');
        } finally {
            \spl_autoload_unregister($loader);
        }

        static::assertSame([], $container->getParseErrors());
        static::assertSame(['A' => null, 'B' => 1], \array_map(static fn ($constant) => $constant->value, $container->getConstants()));
    }

    /**
     * @dataProvider provideDynamicConstantExpressions
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideDynamicConstantExpressions')]
    public function testDynamicNamesInConstantsAreValid(string $expression): void
    {
        foreach ([ParserOptions::astOnly(), null] as $options) {
            $container = PhpCodeParser::getFromString(
                "<?php class DynamicConstantName { const BEFORE = 'b'; const A = {$expression}; const AFTER = 1; } const B = {$expression};",
                options: $options
            );

            static::assertSame([], $container->getParseErrors());
            static::assertSame(
                ['BEFORE' => 'b', 'A' => null, 'AFTER' => 1],
                \array_map(static fn ($constant) => $constant->value, $container->getClass('DynamicConstantName')->constants ?? [])
            );
            static::assertNull($container->getConstants()['B']->value);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDynamicConstantExpressions(): iterable
    {
        yield 'dynamic class constant (PHP 8.3)' => ['self::{"BEFORE"}'];
        yield 'dynamic class constant from a constant' => ['Foo::{Foo::class}'];
        yield 'dynamic property' => ['(new A)->{new B}'];
        yield 'dynamic nullsafe property' => ['(null)?->{new B}'];
    }

    public function testAFileWhoseModelsCannotBeReadIsReportedAndTheOthersAreKept(): void
    {
        $directory = \sys_get_temp_dir() . '/spcp-unreadable-' . \bin2hex(\random_bytes(6));
        \mkdir($directory);
        // Enough files for a parallel run.
        for ($i = 0; $i < 24; ++$i) {
            \file_put_contents("{$directory}/f{$i}.php", "<?php class Good{$i} {}");
        }
        \file_put_contents(
            "{$directory}/bad.php",
            "<?php\nclass Before {}\n\n#[Attr(...)]\nclass Unreadable { const LOST = 1; }\nclass After {}"
        );

        try {
            $containers = [
                PhpCodeParser::getFromDirectory($directory, options: ParserOptions::astOnly()),
                PhpCodeParser::getFromDirectory($directory, options: ParserOptions::astOnlyParallel()),
                PhpCodeParser::getFromDirectory($directory),
            ];
        } finally {
            \array_map('unlink', \glob($directory . '/*.php') ?: []);
            \rmdir($directory);
        }

        foreach ($containers as $container) {
            static::assertCount(26, $container->getClasses());
            static::assertNotNull($container->getClass('Before'));
            static::assertNotNull($container->getClass('After'));
            static::assertNull($container->getClass('Unreadable'));

            $errors = $container->getParseErrors();
            static::assertCount(1, $errors);
            static::assertStringContainsString('Cannot create Closure as attribute argument', $errors[0]);
            static::assertStringContainsString("{$directory}/bad.php", $errors[0]);
            static::assertStringContainsString('on line 4', $errors[0]);
        }
    }

    /**
     * @dataProvider provideInvalidSources
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideInvalidSources')]
    public function testInvalidSourcesAreReportedWithoutWarnings(string $code, string $expectedError): void
    {
        $diagnostics = [];
        \set_error_handler(static function (int $level, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;

            return true;
        });

        try {
            $container = $this->parse($code);
        } finally {
            \restore_error_handler();
        }

        static::assertSame([], $diagnostics);
        static::assertStringContainsString($expectedError, \implode("\n", $container->getParseErrors()));
        static::assertNotNull($container->getClass('Kept') ?? $container->getClass('N\Kept'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidSources(): iterable
    {
        yield 'attribute with a placeholder' => [
            '<?php class Kept {} #[Attr(...)] class Broken {}',
            'Cannot create Closure as attribute argument',
        ];
        yield 'attribute with a syntax error' => ['<?php class Kept {} #[Attr($a->)] class Broken {}', 'Syntax error'];
        yield 'nested namespaces' => [
            '<?php namespace N { class Kept {} namespace Nested; class Other {} }',
            'Namespace declarations cannot be nested',
        ];
    }

    private function parse(string $code): ParserContainer
    {
        return PhpCodeParser::getFromString($code, options: ParserOptions::astOnly());
    }

    /**
     * Newer PHP versions report some of these keys as deprecated, so they are not loaded
     * to compare them like in DifferentialConstantValueTest.
     */
    public function testArrayKeysAreConvertedLikePhpDoes(): void
    {
        $constants = PhpCodeParser::getFromString(
            <<<'PHP'
                <?php
                class ArrayKeys
                {
                    const CONVERTED = [null => 'a', 1.9 => 'b', '3' => 'c', 'd'];
                    const TOO_LARGE = [1e100 => 'a'];
                    const INVALID = [[] => 'a'];
                }
                PHP,
            options: ParserOptions::astOnly()
        )->getClass('ArrayKeys')?->constants;

        self::assertNotNull($constants);
        self::assertSame(['' => 'a', 1 => 'b', 3 => 'c', 4 => 'd'], $constants['CONVERTED']->value);
        self::assertNull($constants['TOO_LARGE']->value);
        self::assertNull($constants['INVALID']->value);
        self::assertSame('array', $constants['INVALID']->type);
    }
}

class LoadedConstantReferences
{
    public static int $property = 1;

    protected const PROTECTED = 'protected';
    private const PRIVATE = 'private';

    public function method(int $parameter = 1): string
    {
        return self::PRIVATE . $parameter;
    }
}
