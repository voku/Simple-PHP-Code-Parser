<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Helper;

use phpDocumentor\Reflection\DocBlock\Tag;
use phpDocumentor\Reflection\DocBlock\TagFactory;
use phpDocumentor\Reflection\Types\Context;

/**
 * Memoizes single PHPDoc tags.
 *
 * Different docblocks often contain the same tag: "@return void", the parameters of
 * overridden methods, or annotations without a value. Each occurrence is an object of its
 * own because DocBlock::removeTag() compares identities.
 *
 * The cache is bounded like the one of MemoizingDocBlockFactory.
 *
 * @internal
 */
final class MemoizingTagFactory implements TagFactory
{
    private const MAX_ENTRIES = 4096;

    /** @var array<string, Tag> */
    private array $cache = [];

    private readonly DocContextKeys $contextKeys;

    public function __construct(private readonly TagFactory $inner)
    {
        $this->contextKeys = new DocContextKeys();
    }

    public function create(string $tagLine, ?Context $context = null): Tag
    {
        $key = ($context === null ? '' : $this->contextKeys->keyFor($context)) . $tagLine;
        if (isset($this->cache[$key])) {
            return clone $this->cache[$key];
        }

        $tag = $this->inner->create($tagLine, $context);

        if (\count($this->cache) >= self::MAX_ENTRIES) {
            $this->cache = [];
        }

        return $this->cache[$key] = $tag;
    }

    /**
     * @param mixed $value
     */
    public function addParameter(string $name, $value): void
    {
        $this->cache = [];
        $this->inner->addParameter($name, $value);
    }

    public function addService(object $service): void
    {
        $this->cache = [];
        $this->inner->addService($service);
    }

    /**
     * @param class-string<Tag>|\phpDocumentor\Reflection\DocBlock\Tags\Factory\Factory $handler
     */
    public function registerTagHandler(string $tagName, $handler): void
    {
        $this->cache = [];
        $this->inner->registerTagHandler($tagName, $handler);
    }
}
