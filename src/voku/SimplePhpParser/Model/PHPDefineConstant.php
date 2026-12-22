<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Model;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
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
            $constName = $this->getConstantFQN($node, (string)$node->args[0]->value->value);
        } else {
            $constName = '';
        }

        if (\in_array($constName, ['null', 'true', 'false'], true)) {
            $constName = \strtoupper($constName);
        }

        $this->name = $constName;

        $valueNode = $node->args[1] ?? null;
        $value = $valueNode instanceof Arg
            ? Utils::getPhpParserValueFromNode($valueNode, null, $this->parserContainer)
            : Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER;
        if ($value !== Utils::GET_PHP_PARSER_VALUE_FROM_NODE_HELPER) {
            $this->value = $value;
            $this->type = Utils::normalizePhpType(\gettype($value));
        }

        $this->collectTags($node);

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
