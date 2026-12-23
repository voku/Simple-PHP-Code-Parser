<?php

declare(strict_types=1);

namespace voku\tests\fixtures\ConstantValues;

use voku\tests\fixtures\ConstantValues\Other as Alias;

const REFERENCE = Alias::VALUE;
const REFERENCE_TO_NAMESPACED = TOP_LEVEL . '!';

\define('CONSTANT_VALUES_DEFINED', 1 + 2);
\define('voku\tests\fixtures\ConstantValues\DEFINED', ['key' => Alias::VALUE]);

/**
 * Nothing in here refers to application code: every value has to be known.
 */
class Literals
{
    public const INT = 42;
    public const HEX = 0x1F;
    public const OCTAL = 0o17;
    public const BINARY = 0b101;
    public const SEPARATOR = 1_000;
    public const OVERFLOW = 9223372036854775808;
    public const MIN = -9223372036854775807 - 1;
    public const FLOAT = 1.5;
    public const EXPONENT = 1e3;
    public const NEGATIVE = -1.5;
    public const POSITIVE = +5;
    public const SINGLE_QUOTED = 'a\'b\n';
    public const DOUBLE_QUOTED = "a\n\x41\u{e4}";
    public const HEREDOC = <<<TEXT
        one
          two
        TEXT;
    public const EMPTY = '';
    public const TRUE = true;
    public const FALSE = false;
    public const NULL = null;

    public const PRECEDENCE = 1 + 2 * 3;
    public const DIVISION = 7 / 2;
    public const EVEN_DIVISION = 6 / 2;
    public const MODULO = -7 % 3;
    public const POWER = -2 ** 2;
    public const SHIFT = 1 << 4 | 1;
    public const BITS = (5 ^ 3) & ~1;
    public const CONCAT = 'a' . 1 . 2.0 . true . null;
    public const SPACESHIP = 3 <=> 2;
    public const EQUAL = '1' == 1;
    public const IDENTICAL = '1' === 1;
    public const LOGIC = \PHP_INT_SIZE > 2 && \PHP_INT_SIZE < 2 || !\E_ALL;
    public const LOGIC_XOR = (\PHP_INT_SIZE > 2 xor \E_ALL > 2);

    public const TERNARY = \PHP_INT_SIZE > 2 ? 'yes' : 'no';
    public const NESTED_TERNARY = \PHP_INT_SIZE > 2 ? (\PHP_INT_SIZE < 2 ? 1 : 2) : 3;
    public const SHORT_TERNARY = \PHP_INT_SIZE % 2 ?: 'fallback';
    public const COALESCE = null ?? 'fallback';
    public const COALESCE_OFFSET = ['a' => 1]['b'] ?? 'none';
    public const OFFSET = ['x' => ['y' => 'z']]['x']['y'];
    public const STRING_OFFSET = 'abc'[1];

    public const LIST = [1, 2, 3];
    public const MIXED = array(1, 'x' => 2, 3);
    public const NUMERIC_KEYS = ['1' => 'a', '01' => 'b', -5 => 'c', 7 => 'd', 'e'];
    public const BOOLEAN_KEYS = [false => 'a', true => 'b', 'c'];
    public const DUPLICATE_KEYS = ['a' => 1, 'b' => 2, 'a' => 3];
    public const COMPUTED_KEYS = [1 + 1 => 'a', 'k' . 'ey' => ['nested' => [2 ** 3 => null]]];
    public const SPREAD = [0, ...[1, 2], ...['key' => 3], ...[7 => 4], 5];
    public const UNION = ['a' => 1] + ['a' => 2, 'b' => 3];

    public const PHP_CONSTANT = PHP_INT_SIZE;
    public const PHP_CONSTANT_IN_ARRAY = [\E_ALL => M_PI];
    public const CLASS_NAME = Alias::class;
    public const CLASS_NAME_OF_SELF = SELF::class;
    public const CLASS_NAME_AS_KEY = [Alias::class => ['class' => \Not\Loaded::class]];

    public int $sum = 1 + 1;
    /** @var array<mixed> */
    public array $spread = [...[1, 2], true => 'x'];
    public ?string $null = null;
    public static string $static = 'a' . 'b';

    /**
     * @param array<mixed> $array
     */
    public function parameters(int $sum = 1 + 1, array $array = [true => [...['a' => 1]]], ?string $null = null): void
    {
    }
}

/**
 * Known with reflection enrichment. AST-only, each of these is right or unknown.
 */
class References extends Base implements Limits
{
    public const INT = 42;
    public const LIST = [1, 2, 3];
    public const OVERRIDDEN = 'child';
    private const SECRET = 'secret';

    public const OF_SELF = self::INT;
    public const OF_SELF_IN_ANOTHER_CASE = SELF::INT;
    public const OF_SELF_BY_NAME = References::INT;
    public const OF_PRIVATE = self::SECRET;
    public const OF_PARENT = parent::VALUE;
    public const OF_OVERRIDDEN_PARENT = parent::OVERRIDDEN;
    public const INHERITED = self::VALUE;
    public const PROTECTED = self::GUARDED;
    public const OF_INTERFACE = Limits::NEXT;
    public const FROM_INTERFACE = self::MAX;
    public const OF_OTHER = Other::VALUE;
    public const OF_ALIAS = Alias::VALUE;
    public const PARENT_NAME = parent::class;

    public const ENUM_CASE = Suit::Spades;
    public const PURE_ENUM_CASE = Size::Small;
    public const ENUM_CASE_THROUGH_CONSTANT = Suit::DEFAULT;
    public const ENUM_CONSTANT = Suit::LABEL;
    public const NAMESPACED = TOP_LEVEL;

    public const OPERATION = -self::INT + Limits::MAX;
    public const CONCAT = self::SECRET . Other::VALUE;
    public const TERNARY = self::INT > 40 ? Other::VALUE : 'small';
    public const COALESCE = Other::LIST['missing'] ?? self::INT;
    public const OFFSET = Other::LIST['b'];

    public const KEYS = [self::INT => 'a', Other::KEY => ['nested' => [Suit::LABEL => self::LIST]], 'b'];
    public const ELEMENTS = [self::SECRET, Other::VALUE, [self::GUARDED], null];
    public const SPREAD = [0, ...self::LIST, ...Other::LIST, 4];

    public const MAGIC_CLASS = __CLASS__;
    public const MAGIC_NAMESPACE = __NAMESPACE__;
    public const MAGIC_LINE = __LINE__;
    public const MAGIC_FILE = __FILE__;
    public const MAGIC_DIRECTORY = __DIR__;
    public const MAGIC_FUNCTION = __FUNCTION__;
    public const MAGIC_IN_ARRAY = [__CLASS__ => __LINE__];

    public int $int = self::INT;
    public string $private = self::SECRET;
    public string $protected = self::GUARDED;
    /** @var array<mixed> */
    public array $keys = [self::SECRET => 1, 'other' => Other::LIST];
    /** @var array<mixed> */
    public array $elements = [self::SECRET, self::GUARDED];
    /** @var array<mixed> */
    public array $spread = [...self::LIST, 4];
    public static int $static = self::INT * 2;
    public string $ofParent = parent::VALUE;
    public int $ofInterface = Limits::MAX;
    public string $magic = __CLASS__;

    /**
     * @param array<mixed> $array
     */
    public function parameters(
        int $int = self::INT,
        string $concat = Other::VALUE . 'x',
        array $array = [self::SECRET, Other::KEY => [...self::LIST]],
        Suit $case = Suit::Hearts,
        string $parent = parent::VALUE,
        string $namespaced = TOP_LEVEL,
        string $method = __METHOD__,
    ): void {
    }
}
