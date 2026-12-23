<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Helper;

use PhpParser\ErrorHandler;

final class ParserErrorHandler extends ErrorHandler\Collecting
{
    /**
     * @param string|null $fileName the file the source is from, null if it is not from a file
     */
    public function __construct(public readonly ?string $fileName = null)
    {
    }
}
