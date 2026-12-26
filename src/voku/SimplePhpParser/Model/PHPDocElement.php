<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Model;

use PhpParser\Node;
use voku\SimplePhpParser\Parsers\Helper\DocFactoryProvider;
use voku\SimplePhpParser\Parsers\Helper\Utils;

trait PHPDocElement
{
    /**
     * @var \phpDocumentor\Reflection\DocBlock\Tag[]
     */
    public array $linkTags = [];

    /**
     * @var \phpDocumentor\Reflection\DocBlock\Tag[]
     */
    public array $seeTags = [];

    /**
     * @var \phpDocumentor\Reflection\DocBlock\Tag[]
     */
    public array $sinceTags = [];

    /**
     * @var \phpDocumentor\Reflection\DocBlock\Tag[]
     */
    public array $deprecatedTags = [];

    /**
     * @var \phpDocumentor\Reflection\DocBlock\Tag[]
     */
    public array $metaTags = [];

    /**
     * @var \phpDocumentor\Reflection\DocBlock\Tag[]
     */
    public array $internalTags = [];

    /**
     * @var \phpDocumentor\Reflection\DocBlock\Tag[]
     */
    public array $removedTags = [];

    /**
     * The text of the tags by their name. Only the last one is left if a tag is repeated, see $tagsByName.
     *
     * @var string[]
     *
     * @phpstan-var array<string, string>
     */
    public array $tagNames = [];

    /**
     * The text of all tags, grouped by their name.
     *
     * @var array<string, list<string>>
     */
    public array $tagsByName = [];

    public bool $hasLinkTag = false;

    public bool $hasSeeTag = false;

    public bool $hasSinceTag = false;

    public bool $hasDeprecatedTag = false;

    public bool $hasMetaTag = false;

    /**
     * @var bool
     */
    public bool $hasInternalTag = false;

    public bool $hasRemovedTag = false;

    protected function collectTags(Node $node): void
    {
        $this->collectTagsFromDocComment((string) $node->getDocComment());
    }

    protected function collectTagsFromDocComment(string $docComment): void
    {
        if ($docComment !== '') {
            try {
                $phpDoc = DocFactoryProvider::getDocFactory()->create($docComment);

                $tags = $phpDoc->getTags();
                $tagNames = [];
                $tagTexts = [];
                $tagsByName = [];
                foreach ($tags as $tag) {
                    $tagName = $tag->getName();
                    $tagText = $tag->render();
                    $tagNames[$tagName] = \in_array($tagName, Utils::TAGS_WITH_LINE_PREFIX, true)
                        ? Utils::removeLinePrefixInQuotes($tagText)
                        : $tagText;
                    $tagTexts[$tagName][] = $tagNames[$tagName];
                    $tagsByName[$tagName][] = $tag;
                }

                // The source replaces what was read from an already loaded declaration.
                $this->tagNames = $tagNames;
                $this->tagsByName = $tagTexts;
                $this->linkTags = $tagsByName['link'] ?? [];
                $this->seeTags = $tagsByName['see'] ?? [];
                $this->sinceTags = $tagsByName['since'] ?? [];
                $this->deprecatedTags = $tagsByName['deprecated'] ?? [];
                $this->metaTags = $tagsByName['meta'] ?? [];
                $this->internalTags = $tagsByName['internal'] ?? [];
                $this->removedTags = $tagsByName['removed'] ?? [];

                $this->hasLinkTag = $this->linkTags !== [];
                $this->hasSeeTag = $this->seeTags !== [];
                $this->hasSinceTag = $this->sinceTags !== [];
                $this->hasDeprecatedTag = $this->deprecatedTags !== [];
                $this->hasMetaTag = $this->metaTags !== [];
                $this->hasInternalTag = $this->internalTags !== [];
                $this->hasRemovedTag = $this->removedTags !== [];
            } catch (\Exception $e) {
                $tmpErrorMessage = $this->name . ':' . ($this->line ?? '?') . ' | ' . \print_r($e->getMessage(), true);
                $this->parseError[\md5($tmpErrorMessage)] = $tmpErrorMessage;
            }
        }
    }
}
