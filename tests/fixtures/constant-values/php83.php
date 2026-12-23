<?php

declare(strict_types=1);

namespace voku\tests\fixtures\ConstantValues;

class References83
{
    public const string TYPED = 'typed';
    public const int|string TYPED_REFERENCE = Other::VALUE;
    public const DYNAMIC = self::{'TYPED'};
    public const DYNAMIC_FROM_CONSTANT = Other::{'VA' . 'LUE'};
}
