<?php

declare(strict_types=1);

namespace voku\tests\fixtures\DocBlocks;

trait ServiceTrait
{
    /**
     * From the trait.
     *
     * With more details.
     *
     * @deprecated use fromParent()
     */
    public function fromTrait(): void
    {
    }

    public function withoutDocBlock(): void
    {
    }
}
