<?php

declare(strict_types=1);

namespace voku\tests\fixtures\ConstantValues;

trait TraitWithConstants
{
    public const LITERAL = 'trait' . 1;
}

class References82
{
    use TraitWithConstants;

    public const CASE_VALUE = Suit::Hearts->value;
    public const CASE_NAME = Size::Small?->name;
    public const CASE_AS_KEY = [Suit::Hearts->value => Suit::Spades->name];

}
