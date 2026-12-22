<?php

declare(strict_types=1);

namespace voku\tests;

use phpDocumentor\Reflection\DocBlock;
use phpDocumentor\Reflection\DocBlock\Description;
use phpDocumentor\Reflection\DocBlock\Tag;
use phpDocumentor\Reflection\DocBlock\TagFactory;
use phpDocumentor\Reflection\DocBlock\Tags\Generic;
use phpDocumentor\Reflection\DocBlockFactoryInterface;
use phpDocumentor\Reflection\Types\Context;
use PHPUnit\Framework\TestCase;
use voku\SimplePhpParser\Parsers\Helper\MemoizingDocBlockFactory;
use voku\SimplePhpParser\Parsers\Helper\MemoizingTagFactory;
use voku\SimplePhpParser\Parsers\Helper\ParserOptions;
use voku\SimplePhpParser\Parsers\PhpCodeParser;

final class DocBlockMemoizationTest extends TestCase
{
    public function testRemovingATagDoesNotMutateLaterResults(): void
    {
        $factory = MemoizingDocBlockFactory::createInstance();
        $doc = "/**\n * Summary.\n * @return int\n */";

        $first = $factory->create($doc);
        $first->removeTag($first->getTagsByName('return')[0]);
        $second = $factory->create($doc);

        static::assertNotSame($first, $second);
        static::assertCount(0, $first->getTagsByName('return'));
        static::assertCount(1, $second->getTagsByName('return'));
        static::assertSame('int', (string) $second->getTagsByName('return')[0]->getType());
    }

    public function testRemovingARepeatedTagKeepsTheOtherOccurrence(): void
    {
        $docBlock = MemoizingDocBlockFactory::createInstance()->create("/**\n * @see A\n * @see B\n * @see A\n */");
        $docBlock->removeTag($docBlock->getTags()[2]);

        $remaining = \array_map(static fn (Tag $tag): string => $tag->render(), \array_values($docBlock->getTags()));
        static::assertSame(['@see \\A', '@see \\B'], $remaining);
    }

    public function testAMissingContextReachesTheWrappedFactory(): void
    {
        $inner = $this->createStub(DocBlockFactoryInterface::class);
        $inner->method('create')->willReturnCallback(
            static fn ($docblock, $context): DocBlock => new DocBlock($context === null ? 'no context' : 'context')
        );
        $factory = new MemoizingDocBlockFactory($inner);

        static::assertSame('no context', $factory->create('/** Demo. */')->getSummary());
        static::assertSame('context', $factory->create('/** Demo. */', new Context(''))->getSummary());
        static::assertSame('no context', $factory->create('/** Demo. */')->getSummary());
    }

    public function testDifferentNamespaceContextIsNotShared(): void
    {
        $factory = MemoizingDocBlockFactory::createInstance();
        $doc = "/**\n * @return Foo\n */";

        $a = $factory->create($doc, new \phpDocumentor\Reflection\Types\Context('A'));
        $b = $factory->create($doc, new \phpDocumentor\Reflection\Types\Context('B'));

        static::assertNotSame($a, $b);
        static::assertSame('\\A\\Foo', (string) $a->getTagsByName('return')[0]->getType());
        static::assertSame('\\B\\Foo', (string) $b->getTagsByName('return')[0]->getType());
    }

    public function testDifferentTextIsNotShared(): void
    {
        $factory = MemoizingDocBlockFactory::createInstance();

        static::assertNotSame($factory->create('/** One. */'), $factory->create('/** Two. */'));
    }

    public function testDifferentImportAliasesResolveIndependently(): void
    {
        $factory = MemoizingDocBlockFactory::createInstance();
        $doc = '/** @return Alias */';

        $a = $factory->create($doc, new \phpDocumentor\Reflection\Types\Context('Same', ['Alias' => 'First\\Type']));
        $b = $factory->create($doc, new \phpDocumentor\Reflection\Types\Context('Same', ['Alias' => 'Second\\Type']));

        static::assertSame('\\First\\Type', (string) $a->getTagsByName('return')[0]->getType());
        static::assertSame('\\Second\\Type', (string) $b->getTagsByName('return')[0]->getType());
    }

    public function testTheSameTagInDifferentDocblocksUsesItsOwnContext(): void
    {
        $factory = MemoizingDocBlockFactory::createInstance();
        $first = "/**\n * First.\n * @param Alias \$a {@see Alias}\n */";
        $second = "/**\n * Second.\n * @param Alias \$a {@see Alias}\n */";

        $tags = [];
        foreach ([$first, $second] as $doc) {
            $tags[] = $factory->create($doc)->getTagsByName('param')[0];
            $tags[] = $factory->create($doc, new \phpDocumentor\Reflection\Types\Context('A'))->getTagsByName('param')[0];
            $tags[] = $factory->create($doc, new \phpDocumentor\Reflection\Types\Context('A', ['Alias' => 'B\\Type']))->getTagsByName('param')[0];
        }

        $types = \array_map(static fn ($tag): string => (string) $tag->getType(), $tags);
        static::assertSame(['\\Alias', '\\A\\Alias', '\\B\\Type', '\\Alias', '\\A\\Alias', '\\B\\Type'], $types);
        static::assertSame('@param \\B\\Type $a {@see \\B\\Type}', $tags[5]->render());
    }

    public function testRegisteringAHandlerInvalidatesMemoizedTags(): void
    {
        $inner = new class implements TagFactory {
            public string $suffix = 'before';

            public int $created = 0;

            public function create(string $tagLine, ?\phpDocumentor\Reflection\Types\Context $context = null): Tag
            {
                ++$this->created;

                return new Generic('demo', new Description($this->suffix));
            }

            public function addParameter(string $name, $value): void
            {
            }

            public function addService(object $service): void
            {
            }

            public function registerTagHandler(string $tagName, $handler): void
            {
                $this->suffix = 'after';
            }
        };
        $factory = new MemoizingTagFactory($inner);

        static::assertSame('@demo before', $factory->create('@demo')->render());
        static::assertSame('@demo before', $factory->create('@demo')->render());
        static::assertSame(1, $inner->created);

        $factory->registerTagHandler('demo', Generic::class);

        static::assertSame('@demo after', $factory->create('@demo')->render());
    }

    public function testExplicitLocationsArePreserved(): void
    {
        $factory = MemoizingDocBlockFactory::createInstance();
        $doc = '/** Summary. */';
        $firstLocation = new \phpDocumentor\Reflection\Location(1, 2);
        $secondLocation = new \phpDocumentor\Reflection\Location(3, 4);

        static::assertSame($firstLocation, $factory->create($doc, null, $firstLocation)->getLocation());
        static::assertSame($secondLocation, $factory->create($doc, null, $secondLocation)->getLocation());
        static::assertNull($factory->create($doc)->getLocation());
    }

    public function testDocblocksRemainCorrectAfterCacheTurnover(): void
    {
        $factory = MemoizingDocBlockFactory::createInstance();
        $doc = '/** Original. @return int */';
        $original = $factory->create($doc);

        for ($i = 0; $i < 2050; ++$i) {
            $factory->create('/** Summary ' . $i . '. */');
        }

        static::assertSame($original->getSummary(), $factory->create($doc)->getSummary());
    }

    public function testDirectoryParseSeesEditsMadeWithinTheSameSecond(): void
    {
        $dir = \sys_get_temp_dir() . '/spcp-fresh-' . \bin2hex(\random_bytes(4));
        \mkdir($dir);
        $file = $dir . '/Fresh.php';

        try {
            \file_put_contents($file, '<?php class FreshOne {}');
            \touch($file, 1700000000);
            $first = PhpCodeParser::getFromDirectory($dir, [], [], [], ParserOptions::astOnly());

            \file_put_contents($file, '<?php class FreshTwo {}');
            \touch($file, 1700000000);
            $second = PhpCodeParser::getFromDirectory($dir, [], [], [], ParserOptions::astOnly());

            static::assertSame(['FreshOne'], \array_keys($first->getClasses()));
            static::assertSame(['FreshTwo'], \array_keys($second->getClasses()));
        } finally {
            @\unlink($file);
            @\rmdir($dir);
        }
    }
}
