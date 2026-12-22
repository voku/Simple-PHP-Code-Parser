<?php

declare(strict_types=1);

namespace voku\tests;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Lexer;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\TestCase;
use voku\SimplePhpParser\Parsers\Helper\BodySkippingLexer;
use voku\SimplePhpParser\Parsers\Helper\ParserOptions;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

/**
 * Function bodies are left out before parsing. That must never hide a declaration or an error.
 *
 * @internal
 */
final class BodySkippingTest extends TestCase
{
    /** Pattern, the PHP version that has a token for it, and a class of php-parser versions that know it. */
    private const NEW_TOKENS = [
        '/__PROPERTY__/'    => [80400, \PhpParser\Node\Scalar\MagicConst\Property::class],
        '/\(void ?\)|\|>/' => [80500, \PhpParser\Node\Expr\BinaryOp\Pipe::class],
    ];

    /**
     * @dataProvider provideBodiesPhpAcceptsButPhpParserReports
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideBodiesPhpAcceptsButPhpParserReports')]
    public function testErrorsInsideOfBodiesAreStillReported(string $body, string $expectedError): void
    {
        foreach ([
            "<?php function demo() {\n{$body}\n}",
            "<?php namespace N; class T { public function demo(): void { {$body} } public int \$after = 1; }",
        ] as $code) {
            $errors = PhpCodeParser::getFromString($code, options: ParserOptions::astOnly())->getParseErrors();

            self::assertNotSame([], $errors, $code);
            self::assertStringContainsString($expectedError, \implode("\n", $errors), $code);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideBodiesPhpAcceptsButPhpParserReports(): iterable
    {
        yield 'syntax error' => ['$x = ;', 'Syntax error'];
        yield 'unclosed call' => ['foo(1;', 'Syntax error'];
        yield 'try without handler' => ['try { foo(); }', 'Cannot use try without catch or finally'];
        yield 'nested try without handler' => [
            'try { try { foo(); } } catch (\Exception $e) {}',
            'Cannot use try without catch or finally',
        ];
        yield 'fully qualified self' => ['new \self;', "'\\self' is an invalid class name"];
        yield 'fully qualified parent in a type' => ['$f = fn (\PARENT $x) => 1;', "'\\PARENT' is an invalid class name"];
        yield 'fully qualified static' => ['\static::foo();', "'\\static' is an invalid class name"];
        yield 'relative self' => ['$a instanceof namespace\self;', "'\\self' is an invalid class name"];
        yield 'variadic default' => ['$f = function (...$x = []) {};', 'Variadic parameter cannot have a default value'];
    }

    /**
     * @dataProvider provideBodiesWithVersionDependentErrors
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideBodiesWithVersionDependentErrors')]
    public function testEveryErrorOfTheCompleteParseIsKept(string $body): void
    {
        // The complete parse, which is the reference here, fails for tokens php-parser does not know.
        foreach (self::NEW_TOKENS as $pattern => [$phpVersion, $supportingClass]) {
            if (\PHP_VERSION_ID >= $phpVersion && !\class_exists($supportingClass) && \preg_match($pattern, $body) === 1) {
                self::markTestSkipped('This php-parser version does not know a token of the running PHP.');
            }
        }

        $code = "<?php function demo() {\n{$body}\n}";
        $errorHandler = new Collecting();
        self::newestParser()->parse($code, $errorHandler);

        $errors = PhpCodeParser::getFromString($code, options: ParserOptions::astOnly())->getParseErrors();

        self::assertSame($errorHandler->hasErrors(), $errors !== []);
    }

    /**
     * PHP accepts all of these; what is reported depends on the installed php-parser version.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideBodiesWithVersionDependentErrors(): iterable
    {
        yield 'empty array element' => ['$x = [1, , 2];'];
        yield 'leading empty array element' => ['$x = [, 2];'];
        yield 'leading empty long array element' => ['$x = array(, 2);'];
        yield 'alternative array syntax' => ['$x{0};'];
        yield 'alternative array syntax behind a call' => ['$y = foo(){0};'];
        yield 'alternative array syntax behind a method named match' => ['$y = Foo::match($a){0};'];
        yield 'alternative array syntax behind a match' => ['$y = match ($a) { 1 => 2 }{0};'];
        yield 'alternative array syntax with a dynamic name' => ['$y = foo(){$a->{"b"}};'];
        yield 'void parameter' => ['$f = function (void $x) {};'];
        yield 'void reference parameter' => ['$f = fn (void &$x) => 1;'];
        yield 'void variadic parameter' => ['$f = fn (void ...$x) => 1;'];
        yield 'static catch' => ['try { foo(); } catch (static $e) {}'];
        yield 'static catch in a list' => ['try { foo(); } catch (\Exception|static $e) {}'];
        yield 'array as foreach key' => ['foreach ($a as [$b] => $c) {}'];
        yield 'list as foreach key' => ['foreach ($a as list($b) => $c) {}'];
        yield 'reference as foreach key' => ['foreach ($a as &$b => $c) {}'];
        yield 'void constant or cast' => ['foo((void));'];
        yield 'void cast' => ['(void) foo();'];
        yield 'void cast with a space' => ['(void ) foo();'];
        yield 'class named like a magic constant' => ['new __PROPERTY__;'];
        yield 'pipe into arrow function' => ['$x = 1 |> fn ($y) => $y;'];
        yield 'halt compiler' => ['__halt_compiler();'];
    }

    public function testDeclarationsInsideOfBodiesAreStillFound(): void
    {
        $code = <<<'CODE'
<?php

namespace Demo;

/** @return int */
function first(string $a = 'x'): int
{
    \define('FROM_QUALIFIED_CALL', 1);

    return 1;
}

class Outer
{
    public function anonymous(): object
    {
        return new class {
            public const INNER = 2;

            public function innerMethod(): void {}
        };
    }

    public function nested(): void
    {
        function nestedFunction(int $n): int { return $n; }
    }

    public function conditional(): void
    {
        if (true) {
            DEFINE('FROM_CALL', 'y');
        }
    }

    public function plain(): string
    {
        return self::class . "{$this->a} ${b} {$c['d']}" . $this->{'e'} . match (true) { default => 1 };
    }

    /** @var int[] */
    public array $after = [];
}
CODE;

        $result = PhpCodeParser::getFromString($code, options: ParserOptions::astOnly());

        self::assertSame([], $result->getParseErrors());
        self::assertSame(['Demo\first', 'Demo\nestedFunction'], \array_keys($result->getFunctions()));
        self::assertCount(2, $result->getClasses());
        self::assertSame(
            ['anonymous', 'nested', 'conditional', 'plain'],
            \array_keys($result->getClass('Demo\Outer')?->methods ?? [])
        );
        self::assertSame('int[]', $result->getClass('Demo\Outer')?->properties['after']->typeFromPhpDocExtended);

        $constants = \array_map(static fn ($constant): string => $constant->name, $result->getConstants());
        self::assertStringContainsString('FROM_QUALIFIED_CALL', \implode(',', $constants));
        self::assertStringContainsString('FROM_CALL', \implode(',', $constants));
    }

    public function testDefineIsFoundThroughAnImportedAlias(): void
    {
        $code = '<?php namespace N; use function define as register; function demo() { register("ALIASED", 1); }';

        $constants = PhpCodeParser::getFromString($code, options: ParserOptions::astOnly())->getConstants();

        self::assertCount(1, $constants);
    }

    public function testPositionsBehindSkippedBodiesAreExact(): void
    {
        $body = "\n        \$x = '\u{e4}';\n        // }\n        return <<<TEXT\n            } {\$x}\n            TEXT;\n    ";
        $method = "public function second(int \$n): int\n    {\n        return \$n;\n    }";
        $code = "<?php\n\nclass Demo\n{\n    public function first(): string\n    {{$body}}\n\n    {$method}\n}\n";

        $class = PhpCodeParser::getFromString($code, options: ParserOptions::astOnly())->getClass('Demo');
        self::assertNotNull($class);

        $second = $class->methods['second'];
        $start = (int) \strpos($code, $method);
        self::assertSame($start, $second->startFilePos);
        self::assertSame($start + \strlen($method) - 1, $second->endFilePos);
        self::assertSame(\substr_count($code, "\n", 0, $start) + 1, $second->line);
        self::assertSame((int) $second->line + 3, $second->endLine);

        $first = $class->methods['first'];
        self::assertSame((int) $second->line - 2, $first->endLine);
    }

    public function testTheInternalAstForConsumersKeepsAllBodies(): void
    {
        $ast = PhpCodeParser::getAstFromString('<?php function demo() { foo(); bar(); }');

        self::assertInstanceOf(\PhpParser\Node\Stmt\Function_::class, $ast[0]);
        self::assertCount(2, $ast[0]->stmts);
    }

    /**
     * @dataProvider provideSkippedBodies
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideSkippedBodies')]
    public function testIrrelevantBodiesAreSkipped(string $code, bool $isSkipped): void
    {
        if (!\in_array('tokenize', \get_class_methods(Lexer::class), true)) {
            self::markTestSkipped('php-parser 4 has another lexer API.');
        }

        self::assertTrue(BodySkippingLexer::acceptsSource($code));

        $version = PhpVersion::getNewestSupported();
        $all = (new Lexer\Emulative($version))->tokenize($code);
        $kept = (new BodySkippingLexer($version))->tokenize($code);

        self::assertSame($isSkipped, \count($kept) < \count($all));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideSkippedBodies(): iterable
    {
        yield 'function' => ['<?php function demo() { foo(); }', true];
        yield 'function returning a reference' => ['<?php function &demo() { return $x; }', true];
        yield 'method named like a keyword' => ['<?php class T { function list() { return $this->function(1); } }', true];
        yield 'usual syntax' => [
            '<?php function demo() { try { foreach ($a as [$b, $c]) { $x[] = ["k" => $b]; } } catch (E $e) { return array_map(static fn (int ...$i): string => X::class, $c); } }',
            true,
        ];
        yield 'dynamic names and strings' => ['<?php function demo() { return "{$a->{"b"}} ${c}" . $d::{"e"}(); }', true];
        yield 'match' => ['<?php function demo() { return match ($a) { 1, 2 => "x", default => match (true) { true => 1 } }; }', true];
        yield 'match as condition of a match' => ['<?php function demo() { return match (match ($a) { 1 => foo(2) }) { 2 => 3 }; }', true];
        yield 'names ending like a special class' => ['<?php function demo() { return new \Foo\Self1(\Foo\self::class); }', true];
        yield 'top-level closure' => ['<?php $f = function () { foo(); };', false];
        yield 'abstract method' => ['<?php abstract class T { abstract function a(int $b = (1)); }', false];
        yield 'function constant' => ['<?php class T { const FUNCTION = (1); } if (T::FUNCTION == (1)) { foo(); }', false];
        yield 'anonymous class' => ['<?php function demo() { return new class {}; }', false];
        yield 'nested function' => ['<?php function demo() { function nested() {} }', false];
        yield 'define' => ['<?php function demo() { define("A", 1); }', false];
    }

    public function testDiagnosticsOfTheSyntaxCheckStayInternal(): void
    {
        $reported = [];
        \set_error_handler(static function (int $type, string $message) use (&$reported): bool {
            $reported[] = $message;

            return true;
        });

        try {
            self::assertTrue(BodySkippingLexer::acceptsSource("<?php declare(encoding='UTF-8'); function a() { return (integer) 1; }")
                || !\class_exists(PhpVersion::class));
        } finally {
            \restore_error_handler();
        }

        self::assertSame([], $reported);
    }

    private static function newestParser(): \PhpParser\Parser
    {
        return (new ParserFactory())->createForNewestSupportedVersion();
    }
}
