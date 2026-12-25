<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Model;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Stmt\Expression;
use voku\SimplePhpParser\Parsers\Helper\Utils;

class PHPDefineConstant extends PHPConst
{
    /**
     * @param \PhpParser\Node $node
     * @param null            $dummy
     *
     * @return $this
     */
    public function readObjectFromPhpNode($node, $dummy = null): PHPConst
    {
        \assert($node instanceof FuncCall);

        $this->prepareNode($node);
        $this->prepareSourceRange(null);

        if (
            isset($node->args[0])
            &&
            \property_exists($node->args[0], 'value')
            &&
            \property_exists($node->args[0]->value, 'value')
        ) {
            // define() ignores the namespace it is called in.
            $constName = (string)$node->args[0]->value->value;
        } else {
            $constName = '';
        }

        if (\in_array($constName, ['null', 'true', 'false'], true)) {
            $constName = \strtoupper($constName);
        }

        $this->name = $constName;

        $valueNode = $node->args[1] ?? null;
        if ($valueNode instanceof Arg) {
            $value = Utils::getPhpParserValueFromNode($valueNode, null, $this->parserContainer);
            if ($value !== Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER) {
                $this->value = $value;
            }
            $this->type = self::typeOfValue($valueNode->value, $value);
        }

        // php-parser attaches the docblock to the statement, unless the call is e.g. in parentheses.
        $parentNode = $node->getAttribute('parent');
        $this->collectTags($node->getDocComment() === null && $parentNode instanceof Expression ? $parentNode : $node);

        return $this;
    }

    /**
     * @param \ReflectionClassConstant $constant
     *
     * @return $this
     */
    public function readObjectFromReflection($constant): PHPConst
    {
        $this->name = $constant->getName();
        $this->value = $constant->getValue();
        $this->type = Utils::normalizePhpType(\gettype($this->value));

        return $this;
    }
}
