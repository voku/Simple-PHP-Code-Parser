<?php

declare(strict_types=1);

namespace voku\tests\fixtures\DocBlocks;

/**
 * @since 1.0
 */
abstract class BaseService
{
    /**
     * @deprecated use NEW_LIMIT
     */
    public const OLD_LIMIT = 1;

    /**
     * From the parent.
     *
     * @internal
     */
    public function fromParent(): void
    {
    }
}
