<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Helper;

use PhpParser\ErrorHandler;
use PhpParser\Lexer;
use PhpParser\Lexer\Emulative;
use PhpParser\PhpVersion;
use PhpParser\Token;

/**
 * Drops the tokens of function bodies the models cannot learn anything from.
 *
 * The models describe declarations, but php-parser spends most of its time on the code
 * inside of functions and methods. Tokens carry their own line and offset, so the
 * remaining AST keeps its exact positions; only token positions change, which no
 * model exposes.
 *
 * Without a body its errors would go unnoticed. That is why this is only allowed for
 * sources the running PHP accepts, see acceptsSource(), and why bodies with an error that
 * only php-parser reports at this stage are kept, see scanBody().
 *
 * Needs php-parser 5: version 4 has another lexer API.
 *
 * @internal
 */
final class BodySkippingLexer extends Emulative
{
    private const IGNORED_TOKENS = [
        \T_WHITESPACE  => true,
        \T_COMMENT     => true,
        \T_DOC_COMMENT => true,
    ];

    /** What can stand in front of the closing brace of a block; everything else ends an expression. */
    private const STATEMENT_ENDS = [
        self::COLON             => true,
        self::SEMICOLON         => true,
        self::OPENING_BRACE     => true,
        self::CLOSING_BRACE     => true,
        \T_CLOSE_TAG            => true,
        \T_INLINE_HTML          => true,
        \T_OPEN_TAG             => true,
    ];

    /** Braces behind these contain the name of a member or variable. */
    private const DYNAMIC_NAME_PREFIXES = [
        self::DOLLAR                => true,
        \T_OBJECT_OPERATOR          => true,
        \T_NULLSAFE_OBJECT_OPERATOR => true,
        \T_PAAMAYIM_NEKUDOTAYIM     => true,
    ];

    /** php-parser reports these names when it resolves them; PHP does so when compiling. */
    private const INVALID_CLASS_NAMES = [
        '\\self'            => true,
        '\\parent'          => true,
        '\\static'          => true,
        'namespace\\self'   => true,
        'namespace\\parent' => true,
        'namespace\\static' => true,
    ];

    private const DOLLAR = 36;

    private const OPENING_PARENTHESIS = 40;

    private const CLOSING_PARENTHESIS = 41;

    private const COMMA = 44;

    private const COLON = 58;

    private const SEMICOLON = 59;

    private const EQUALS = 61;

    private const OPENING_BRACKET = 91;

    private const CLOSING_BRACKET = 93;

    private const OPENING_BRACE = 123;

    private const PIPE = 124;

    private const CLOSING_BRACE = 125;

    /**
     * Whether function bodies of this source can be skipped without hiding an error.
     */
    public static function acceptsSource(string $code): bool
    {
        static $isSupported = null;
        $isSupported ??= \in_array('tokenize', \get_class_methods(Lexer::class), true)
            // A newer PHP accepts syntax php-parser would report.
            && \intdiv(\PHP_VERSION_ID, 100) <= \intdiv(PhpVersion::getNewestSupported()->id, 100);

        if (!$isSupported || \stripos($code, 'function') === false) {
            return false;
        }

        // Diagnostics about the parsed source must not reach the application.
        \set_error_handler(static fn (): bool => true);

        try {
            return @\token_get_all($code, \TOKEN_PARSE) !== [];
        } catch (\CompileError) {
            return false;
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @return Token[]
     */
    public function tokenize(string $code, ?ErrorHandler $errorHandler = null): array
    {
        // Only used with php-parser 5, see acceptsSource().
        // @phpstan-ignore staticMethod.notFound
        $tokens = parent::tokenize($code, $errorHandler);
        $mentionsDefine = \stripos($code, 'define') !== false;

        $keptParts = [];
        $keptUntil = 0;
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if ($tokens[$i]->id !== \T_FUNCTION) {
                continue;
            }

            $previous = self::previousToken($tokens, $i);
            if ($previous === \T_USE && $mentionsDefine) {
                // An imported alias may call define() by another name.
                return $tokens;
            }

            $start = $previous === \T_PAAMAYIM_NEKUDOTAYIM ? null : self::findBodyStart($tokens, $i);
            if ($start === null) {
                continue;
            }

            [$end, $isIrrelevant] = self::scanBody($tokens, $start, $mentionsDefine);
            if ($isIrrelevant) {
                $keptParts[] = \array_slice($tokens, $keptUntil, $start + 1 - $keptUntil);
                $keptUntil = $end;
            }
            $i = $end;
        }

        if ($keptParts === []) {
            return $tokens;
        }

        $keptParts[] = \array_slice($tokens, $keptUntil);

        return \array_merge(...$keptParts);
    }

    /**
     * @param Token[] $tokens
     *
     * @return int|null the opening brace of a named function or method, null for closures,
     *                  function imports and methods without a body
     */
    private static function findBodyStart(array $tokens, int $functionIndex): ?int
    {
        $index = self::nextIndex($tokens, $functionIndex);
        if ($tokens[$index]->text === '&') {
            $index = self::nextIndex($tokens, $index);
        }

        if (\preg_match('/^[a-zA-Z_\x80-\xff]/', $tokens[$index]->text) !== 1) {
            return null;
        }

        $index = self::nextIndex($tokens, $index);
        if ($tokens[$index]->id !== self::OPENING_PARENTHESIS) {
            return null;
        }

        return self::findBraceBehindParentheses($tokens, $index);
    }

    /**
     * @param Token[] $tokens
     *
     * @return int|null null if the statement ends without a brace
     */
    private static function findBraceBehindParentheses(array $tokens, int $index): ?int
    {
        // Promoted properties can have hooks, so braces only count behind the parameters.
        $depth = 0;
        $count = \count($tokens);
        for (; $index < $count; ++$index) {
            switch ($tokens[$index]->id) {
                case self::OPENING_PARENTHESIS:
                    ++$depth;

                    break;
                case self::CLOSING_PARENTHESIS:
                    --$depth;

                    break;
                case self::OPENING_BRACE:
                    if ($depth === 0) {
                        return $index;
                    }

                    break;
                case self::SEMICOLON:
                    if ($depth === 0) {
                        return null;
                    }

                    break;
            }
        }

        return null;
    }

    /**
     * Find the end of a body and decide whether it can be skipped.
     *
     * A body matters if it declares something (constants through define(), nested
     * functions, classes) or if it has one of the errors PHP reports when compiling
     * but php-parser reports when parsing or resolving names. If in doubt, the body is kept.
     *
     * @param Token[] $tokens
     *
     * @return array{int, bool} index of the closing brace, true if the body is irrelevant
     */
    private static function scanBody(array $tokens, int $start, bool $mentionsDefine): array
    {
        // true for each open brace that contains an expression instead of statements
        $braces = [];
        $closedExpression = false;
        // true for each open parenthesis that contains the condition of a match
        $parentheses = [];
        $closedMatchCondition = false;
        $tryCount = 0;
        $handlerCount = 0;
        $isIrrelevant = true;
        $previous = 0;
        $count = \count($tokens);

        for ($i = $start; $i < $count; ++$i) {
            $token = $tokens[$i];
            $id = $token->id;
            if (isset(self::IGNORED_TOKENS[$id])) {
                continue;
            }

            switch ($id) {
                case self::OPENING_BRACE:
                    $braces[] = isset(self::DYNAMIC_NAME_PREFIXES[$previous])
                        || ($closedMatchCondition === true && $previous === self::CLOSING_PARENTHESIS);

                    break;

                case self::OPENING_PARENTHESIS:
                    $parentheses[] = $previous === \T_MATCH;

                    break;

                case self::CLOSING_PARENTHESIS:
                    $closedMatchCondition = \array_pop($parentheses);

                    break;

                case \T_CURLY_OPEN:
                case \T_DOLLAR_OPEN_CURLY_BRACES:
                    $braces[] = true;

                    break;

                case self::CLOSING_BRACE:
                    $endsStatement = isset(self::STATEMENT_ENDS[$previous])
                        && !($previous === self::CLOSING_BRACE && $closedExpression);
                    $closedExpression = \array_pop($braces);
                    if (!$closedExpression && !$endsStatement) {
                        // "$string{0}", which PHP still parses but no longer compiles
                        $isIrrelevant = false;
                    }

                    if ($braces === []) {
                        // "Cannot use try without catch or finally"
                        $hasOnlyHandledTry = $tryCount === 0 || ($tryCount === 1 && $handlerCount > 0);

                        return [$i, $isIrrelevant && $hasOnlyHandledTry];
                    }

                    break;

                case \T_TRY:
                    ++$tryCount;

                    break;

                case \T_CATCH:
                case \T_FINALLY:
                    ++$handlerCount;

                    break;

                case self::COMMA:
                    // "Cannot use empty array elements in arrays"
                    if (
                        $previous === self::COMMA
                        || $previous === self::OPENING_BRACKET
                        || $previous === self::OPENING_PARENTHESIS
                    ) {
                        $isIrrelevant = false;
                    }

                    break;

                case \T_CLASS:
                    if ($previous !== \T_PAAMAYIM_NEKUDOTAYIM) {
                        $isIrrelevant = false;
                    }

                    break;

                case \T_FUNCTION:
                    // Only closures declare nothing.
                    $next = self::nextIndex($tokens, $i);
                    if ($tokens[$next]->text === '&') {
                        $next = self::nextIndex($tokens, $next);
                    }
                    if ($tokens[$next]->id !== self::OPENING_PARENTHESIS) {
                        $isIrrelevant = false;
                    }

                    break;

                case \T_STATIC:
                    // "catch (static $e)"
                    $next = $tokens[self::nextIndex($tokens, $i)]->id;
                    if (
                        ($previous === self::OPENING_PARENTHESIS || $previous === self::PIPE)
                        && ($next === \T_VARIABLE || $next === self::PIPE || $next === self::CLOSING_PARENTHESIS)
                    ) {
                        $isIrrelevant = false;
                    }

                    break;

                case \T_AS:
                    if (self::hasUnusualForeachKey($tokens, $i)) {
                        $isIrrelevant = false;
                    }

                    break;

                case \T_MATCH:
                    if ($previous === \T_PAAMAYIM_NEKUDOTAYIM) {
                        // "Foo::match()"
                        $id = \T_STRING;
                    }

                    break;

                case \T_ELLIPSIS:
                    // "Variadic parameter cannot have a default value"
                    $next = self::nextIndex($tokens, $i);
                    if (
                        $tokens[$next]->id === \T_VARIABLE
                        && $tokens[self::nextIndex($tokens, $next)]->id === self::EQUALS
                    ) {
                        $isIrrelevant = false;
                    }

                    break;

                case \T_STRING:
                    $length = \strlen($token->text);
                    if ($length === 4 && \strtolower($token->text) === 'void') {
                        // "void cannot be used as a parameter type"
                        $next = $tokens[self::nextIndex($tokens, $i)];
                        if ($next->id === \T_VARIABLE || $next->id === \T_ELLIPSIS || $next->text === '&') {
                            $isIrrelevant = false;
                        }
                    } elseif ($mentionsDefine && $length === 6 && \strtolower($token->text) === 'define') {
                        $isIrrelevant = false;
                    }

                    break;

                case \T_NAME_QUALIFIED:
                case \T_NAME_FULLY_QUALIFIED:
                case \T_NAME_RELATIVE:
                    $name = \strtolower($token->text);
                    if (isset(self::INVALID_CLASS_NAMES[$name]) || ($mentionsDefine && \str_ends_with($name, '\\define'))) {
                        $isIrrelevant = false;
                    }

                    break;

                case \T_CONST:
                case \T_ENUM:
                case \T_HALT_COMPILER:
                case \T_INTERFACE:
                case \T_OPEN_TAG_WITH_ECHO:
                case \T_TRAIT:
                    $isIrrelevant = false;

                    break;

                default:
                    // Newer syntax without a token constant in every supported version:
                    // "Arrow functions on the right hand side of |> must be parenthesized",
                    // "(void)" is a constant before PHP 8.5 but a cast for php-parser,
                    // and __PROPERTY__ is an ordinary name before PHP 8.4.
                    if (
                        $token->text === '|>'
                        || ($token->text[0] === '(' && \stripos($token->text, 'void') !== false)
                        || \strcasecmp($token->text, '__PROPERTY__') === 0
                    ) {
                        $isIrrelevant = false;
                    }
            }

            $previous = $id;
        }

        return [$count - 1, false];
    }

    /**
     * PHP parses "foreach ($a as [$b] => $c)" and "foreach ($a as &$b => $c)", but compiles neither.
     *
     * @param Token[] $tokens
     */
    private static function hasUnusualForeachKey(array $tokens, int $asIndex): bool
    {
        $index = self::nextIndex($tokens, $asIndex);
        if ($tokens[$index]->id === \T_VARIABLE) {
            return false;
        }

        $depth = 0;
        $count = \count($tokens);
        for (; $index < $count; ++$index) {
            switch ($tokens[$index]->id) {
                case self::OPENING_PARENTHESIS:
                case self::OPENING_BRACKET:
                    ++$depth;

                    break;
                case self::CLOSING_PARENTHESIS:
                case self::CLOSING_BRACKET:
                    if (--$depth < 0) {
                        return false;
                    }

                    break;
                case \T_DOUBLE_ARROW:
                    if ($depth === 0) {
                        return true;
                    }

                    break;
            }
        }

        return false;
    }

    /**
     * @param Token[] $tokens
     */
    private static function nextIndex(array $tokens, int $index): int
    {
        $last = \count($tokens) - 1;
        while ($index < $last && isset(self::IGNORED_TOKENS[$tokens[++$index]->id])) {
            // skip
        }

        return $index;
    }

    /**
     * @param Token[] $tokens
     */
    private static function previousToken(array $tokens, int $index): int
    {
        while (--$index > 0 && isset(self::IGNORED_TOKENS[$tokens[$index]->id])) {
            // skip
        }

        return $index < 0 ? 0 : $tokens[$index]->id;
    }
}
