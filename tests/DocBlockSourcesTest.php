<?php

declare(strict_types=1);

namespace voku\tests;

use PHPUnit\Framework\TestCase;
use voku\SimplePhpParser\Model\PHPClass;
use voku\SimplePhpParser\Model\PHPFunction;
use voku\SimplePhpParser\Parsers\Helper\ParserContainer;
use voku\SimplePhpParser\Parsers\Helper\ParserOptions;
use voku\SimplePhpParser\Parsers\PhpCodeParser;
use voku\tests\fixtures\DocBlocks\Service;

/**
 * The docblock of an element is read no matter where the element is declared.
 *
 * @internal
 */
final class DocBlockSourcesTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/fixtures/doc-blocks/';

    public static function setUpBeforeClass(): void
    {
        require_once self::DIRECTORY . 'declarations/BaseService.php';
        require_once self::DIRECTORY . 'declarations/ServiceTrait.php';
        require_once self::DIRECTORY . 'declarations/functions.php';
        require_once self::DIRECTORY . 'Service.php';
    }

    public function testMethodsOfATraitAndAParentInAnotherFile(): void
    {
        $container = PhpCodeParser::getFromFile(self::DIRECTORY . 'Service.php');
        $methods = $container->getClass(Service::class)->methods ?? [];

        static::assertSame([], $container->getParseErrors());

        static::assertSame('From the class.', $methods['own']->summary);
        static::assertSame([], $methods['own']->tagNames);

        static::assertSame('From the trait.', $methods['fromTrait']->summary);
        static::assertSame('With more details.', $methods['fromTrait']->description);
        static::assertTrue($methods['fromTrait']->hasDeprecatedTag);
        static::assertSame(['deprecated' => '@deprecated use fromParent()'], $methods['fromTrait']->tagNames);

        static::assertSame('From the parent.', $methods['fromParent']->summary);
        static::assertTrue($methods['fromParent']->hasInternalTag);
        static::assertFalse($methods['fromParent']->hasDeprecatedTag);

        static::assertSame('', $methods['withoutDocBlock']->summary);
        static::assertSame([], $methods['withoutDocBlock']->tagNames);
    }

    public function testMethodsInfoContainsTheInheritedDocumentation(): void
    {
        $class = PhpCodeParser::getFromFile(self::DIRECTORY . 'Service.php')->getClass(Service::class);
        static::assertNotNull($class);

        $info = $class->getMethodsInfo();
        static::assertSame("From the trait.\n\nWith more details.", $info['fromTrait']['fullDescription']);
        static::assertTrue($info['fromTrait']['is_deprecated']);
        static::assertTrue($info['fromParent']['is_internal']);

        $info = $class->getMethodsInfo(['public'], true);
        static::assertArrayHasKey('fromParent', $info);
        static::assertArrayNotHasKey('fromTrait', $info);
    }

    public function testTheParsedSourceReplacesTheTagsOfTheLoadedDeclaration(): void
    {
        $container = PhpCodeParser::getFromString('<?php
            namespace voku\tests\fixtures\DocBlocks;

            /** @internal the parsed revision */
            function documented_function(): void {}
        ');

        $function = $container->getFunctions()['voku\tests\fixtures\DocBlocks\documented_function'];
        static::assertSame(['internal' => '@internal the parsed revision'], $function->tagNames);
        static::assertFalse($function->hasDeprecatedTag);
    }

    public function testModelsReadOnlyThroughReflection(): void
    {
        $container = new ParserContainer();

        $class = (new PHPClass($container))->readObjectFromReflection(new \ReflectionClass(Service::class));
        static::assertFalse($class->hasSinceTag);
        static::assertTrue($class->constants['OLD_LIMIT']->hasDeprecatedTag);

        $parent = $container->getClass((string) $class->parentClass);
        static::assertTrue($parent->hasSinceTag ?? null);

        $function = (new PHPFunction($container))->readObjectFromReflection(
            new \ReflectionFunction('voku\tests\fixtures\DocBlocks\documented_function')
        );
        static::assertSame('A function.', $function->summary);
        static::assertSame('With more details.', $function->description);
        static::assertTrue($function->hasDeprecatedTag);
    }

    /**
     * @dataProvider provideParserOptions
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideParserOptions')]
    public function testConstantsHaveTheTagsOfTheirStatement(?ParserOptions $options): void
    {
        $container = PhpCodeParser::getFromString('<?php
            namespace DocBlockSources;

            /** @deprecated global */
            const OLD = 1;
            const PLAIN = 1;

            /** @deprecated define */
            define("OLD_DEFINE", 1);
            define("PLAIN_DEFINE", 1);

            if (!defined("NESTED_DEFINE")) {
                /** @deprecated nested */
                define("NESTED_DEFINE", 1);
            }

            (/** @deprecated call */ define("CALL_DEFINE", 1));

            class Constants {
                /** @deprecated class */
                const OLD = 1;
                const PLAIN = 1;

                /** @since 1.0 */
                const FIRST = 1,
                    /** @since 2.0 */
                    SECOND = 2;
            }

            interface ConstantsInterface {
                /** @deprecated interface */
                const OLD = 1;
            }

            trait ConstantsTrait {
                /** @deprecated trait */
                const OLD = 1;
            }

            enum ConstantsEnum {
                /** @deprecated enum */
                const OLD = 1;
            }
        ', [], $options);

        static::assertSame([], $container->getParseErrors());

        $constants = $container->getConstants();
        static::assertSame(['deprecated' => '@deprecated global'], $constants['\DocBlockSources\OLD']->tagNames);
        static::assertSame([], $constants['\DocBlockSources\PLAIN']->tagNames);
        static::assertSame(['deprecated' => '@deprecated define'], $constants['OLD_DEFINE']->tagNames);
        static::assertSame([], $constants['PLAIN_DEFINE']->tagNames);
        static::assertSame(['deprecated' => '@deprecated nested'], $constants['NESTED_DEFINE']->tagNames);
        static::assertSame(['deprecated' => '@deprecated call'], $constants['CALL_DEFINE']->tagNames);

        $constants = $container->getClass('DocBlockSources\Constants')->constants ?? [];
        static::assertTrue($constants['OLD']->hasDeprecatedTag);
        static::assertSame([], $constants['PLAIN']->tagNames);
        static::assertSame(['since' => '@since 1.0'], $constants['FIRST']->tagNames);
        static::assertSame(['since' => '@since 2.0'], $constants['SECOND']->tagNames);

        static::assertTrue($container->getInterface('DocBlockSources\ConstantsInterface')->constants['OLD']->hasDeprecatedTag ?? null);
        static::assertTrue($container->getTrait('DocBlockSources\ConstantsTrait')->constants['OLD']->hasDeprecatedTag ?? null);
        static::assertTrue($container->getEnum('DocBlockSources\ConstantsEnum')->constants['OLD']->hasDeprecatedTag ?? null);
    }

    /**
     * @return iterable<string, array{ParserOptions|null}>
     */
    public static function provideParserOptions(): iterable
    {
        yield 'default' => [null];
        yield 'AST only' => [ParserOptions::astOnly()];
    }

    public function testQuotedTextWithALineBreakHasNoAsterisk(): void
    {
        $class = PhpCodeParser::getFromString('<?php
            /**
             * @property string $magic a "quoted
             * text" here
             */
            class QuotedText {
                /**
                 * @var string a "quoted
                 * text" here
                 */
                public $property;

                /**
                 * @param array<string, string> $map <p>With ["£" => "
                 * pound "] it is "x".</p>
                 * @param string $quote a "list
                 * * item" and
                 * * item
                 *
                 * @return string a "quoted
                 * text" here
                 *
                 * @deprecated use "one of
                 * * these"
                 */
                public function method($map, $quote) {}
            }
        ', [], ParserOptions::astOnly())->getClass('QuotedText');
        static::assertNotNull($class);

        static::assertSame("string \$magic a \"quoted\ntext\" here", $class->properties['magic']->typeFromPhpDocMaybeWithComment);
        static::assertSame("string a \"quoted\ntext\" here", $class->properties['property']->typeFromPhpDocMaybeWithComment);
        static::assertSame("string a \"quoted\ntext\" here", $class->properties['property']->phpDocRaw);

        $method = $class->methods['method'];
        static::assertSame("string a \"quoted\ntext\" here", $method->returnTypeFromPhpDocMaybeWithComment);
        static::assertSame("string a \"quoted\ntext\" here", $method->returnPhpDocRaw);
        static::assertSame("@return string a \"quoted\ntext\" here", $method->tagNames['return']);
        static::assertSame(
            "array<string, string> \$map <p>With [\"£\" => \"\npound \"] it is \"x\".</p>",
            $method->parameters['map']->typeFromPhpDocMaybeWithComment
        );
        // Only the added asterisk is removed, not the one of a list.
        static::assertSame(
            "string \$quote a \"list\n* item\" and\n* item",
            $method->parameters['quote']->typeFromPhpDocMaybeWithComment
        );
        static::assertSame("@deprecated use \"one of\n* these\"", $method->tagNames['deprecated']);
    }
}
