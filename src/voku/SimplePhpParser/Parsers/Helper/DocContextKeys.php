<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Helper;

use phpDocumentor\Reflection\Types\Context;

/**
 * Cache keys for everything a PHPDoc context contributes to the parsed result.
 *
 * Contexts are immutable and shared by all declarations of one namespace block.
 *
 * @internal
 */
final class DocContextKeys
{
    /**
     * @var \WeakMap<Context, string>
     */
    private \WeakMap $keys;

    public function __construct()
    {
        $this->keys = new \WeakMap();
    }

    public function keyFor(Context $context): string
    {
        return $this->keys[$context] ??= $context->getNamespace()
            . "\0" . \serialize($context->getNamespaceAliases()) . "\0";
    }
}
