<?php

declare(strict_types=1);

namespace voku\tests\fixtures\ConstantValues;

const TOP_LEVEL = 'top-level';

enum Suit: string
{
    case Hearts = 'H';
    case Spades = 'S' . 'p';

    public const DEFAULT = self::Hearts;
    public const LABEL = 'suit';
}

enum Size
{
    case Small;
}

interface Limits
{
    public const MAX = 7;
    public const NEXT = self::MAX + 1;
}

class Other
{
    public const VALUE = 'other-value';
    public const KEY = 'other-key';
    public const LIST = ['a' => 1, 'b' => 2];
}

abstract class Base
{
    public const VALUE = 'base';
    public const OVERRIDDEN = 'base';
    protected const GUARDED = 'guarded';
}
