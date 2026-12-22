<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Helper;

use phpDocumentor\Reflection\DocBlock;
use phpDocumentor\Reflection\DocBlock\DescriptionFactory;
use phpDocumentor\Reflection\DocBlock\StandardTagFactory;
use phpDocumentor\Reflection\DocBlockFactory;
use phpDocumentor\Reflection\DocBlockFactoryInterface;
use phpDocumentor\Reflection\FqsenResolver;
use phpDocumentor\Reflection\Location;
use phpDocumentor\Reflection\Types\Context;

/**
 * Memoizes docblock parsing.
 *
 * The models re-create the same docblock many times (once per element and again for every
 * type-resolution pass), so a typical file asks for the same text several times over.
 * Parsing is the expensive step of model extraction. Return a clone of the cached
 * DocBlock because callers can remove tags from it; the cached template must stay intact.
 *
 * The cache is bounded so a long-running process (a file watcher re-parsing after each
 * edit) cannot grow without limit; it is simply reset when full.
 */
final class MemoizingDocBlockFactory implements DocBlockFactoryInterface
{
    private const MAX_ENTRIES = 2048;

    /** @var array<string, DocBlock> */
    private array $cache = [];

    private readonly DocContextKeys $contextKeys;

    /** What the wrapped factory uses without a context; one instance has one cache key. */
    private readonly Context $emptyContext;

    public function __construct(private readonly DocBlockFactoryInterface $inner)
    {
        $this->contextKeys = new DocContextKeys();
        $this->emptyContext = new Context('');
    }

    /**
     * @param array<string, class-string<\phpDocumentor\Reflection\DocBlock\Tag>> $additionalTags
     */
    public static function createInstance(array $additionalTags = []): DocBlockFactoryInterface
    {
        // reflection-docblock 5 offers no way to put a factory in front of its own.
        if (!\in_array('createInstance', \get_class_methods(StandardTagFactory::class), true)) {
            return new self(DocBlockFactory::createInstance($additionalTags));
        }

        $tagFactory = new MemoizingTagFactory(StandardTagFactory::createInstance(new FqsenResolver()));
        $factory = new DocBlockFactory(new DescriptionFactory($tagFactory), $tagFactory);
        foreach ($additionalTags as $tagName => $tagHandler) {
            $factory->registerTagHandler($tagName, $tagHandler);
        }

        return new self($factory);
    }

    public function create($docblock, ?Context $context = null, ?Location $location = null): DocBlock
    {
        if (!\is_string($docblock) || $location !== null) {
            return $this->inner->create($docblock, $context, $location);
        }

        $context ??= $this->emptyContext;
        $key = $this->contextKeys->keyFor($context) . $docblock;

        if (isset($this->cache[$key])) {
            return clone $this->cache[$key];
        }

        $result = $this->inner->create($docblock, $context);

        if (\count($this->cache) >= self::MAX_ENTRIES) {
            $this->cache = [];
        }

        $this->cache[$key] = $result;

        return clone $result;
    }
}
