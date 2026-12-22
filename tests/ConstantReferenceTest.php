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
        eval($source);

        $container = PhpCodeParser::getFromString('<?php ' . $source);
        static::assertSame([], $container->getParseErrors());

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
}
