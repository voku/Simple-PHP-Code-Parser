<?php

declare(strict_types=1);

namespace voku\tests\fixtures\DocBlocks;

class Service extends BaseService
{
    use ServiceTrait;

    /**
     * From the class.
     */
    public function own(): void
    {
    }
}
