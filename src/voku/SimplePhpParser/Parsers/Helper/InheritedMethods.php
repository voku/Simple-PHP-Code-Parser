<?php

declare(strict_types=1);

namespace voku\SimplePhpParser\Parsers\Helper;

use voku\SimplePhpParser\Model\BasePHPClass;
use voku\SimplePhpParser\Model\PHPClass;
use voku\SimplePhpParser\Model\PHPEnum;
use voku\SimplePhpParser\Model\PHPInterface;
use voku\SimplePhpParser\Model\PHPMethod;

/**
 * Finds the methods a class-like has in PHP, without loading it.
 *
 * @internal
 */
final class InheritedMethods
{
    /**
     * The same interface can be reached in many ways.
     *
     * @var array<string, array<string, PHPMethod>>
     */
    private array $interfaceMethods = [];

    public function __construct(private readonly ParserContainer $parserContainer)
    {
    }

    /**
     * @param array<string, true> $visited class-likes on the way to this one, because broken code can extend itself
     *
     * @return array<string, PHPMethod>
     */
    public function find(BasePHPClass $class, array $visited = []): array
    {
        $visited[$class->name] = true;

        $traitMethods = $this->findInTraits($class, $visited);
        $methods = self::addMissing(
            $class->methods,
            \array_filter($traitMethods, static fn (PHPMethod $method): bool => $method->is_abstract !== true)
        );

        $parentClass = $class instanceof PHPClass && $class->parentClass !== null
            ? $this->parserContainer->getClass($class->parentClass)
            : null;
        if ($parentClass !== null && !isset($visited[$parentClass->name])) {
            $methods = self::addMissing($methods, \array_filter(
                $this->find($parentClass, $visited),
                static fn (PHPMethod $method): bool => $method->access !== 'private'
            ));
        }

        // An abstract method of a trait does not replace the implementation of the parent class.
        $methods = self::addMissing($methods, $traitMethods);

        $interfaceNames = match (true) {
            $class instanceof PHPClass, $class instanceof PHPEnum => $class->interfaces,
            $class instanceof PHPInterface => $class->parentInterfaces,
            default => [],
        };
        foreach ($interfaceNames as $interfaceName) {
            $methods = self::addMissing($methods, $this->findInInterface($interfaceName));
        }

        return $methods;
    }

    /**
     * @return array<string, PHPMethod>
     */
    private function findInInterface(string $name): array
    {
        if (!isset($this->interfaceMethods[$name])) {
            $interface = $this->parserContainer->getInterface($name);

            // An interface that extends itself finds this instead of looking again.
            $this->interfaceMethods[$name] = [];
            $this->interfaceMethods[$name] = $interface !== null ? $this->find($interface) : [];
        }

        return $this->interfaceMethods[$name];
    }

    /**
     * @param array<string, true> $visited
     *
     * @return list<PHPMethod>
     */
    private function findInTraits(BasePHPClass $class, array $visited): array
    {
        $methods = [];
        foreach ($class->traitUses as $traitName) {
            $trait = $this->parserContainer->getTrait($traitName);
            if ($trait === null || isset($visited[$trait->name])) {
                continue;
            }

            foreach ($this->find($trait, $visited) as $method) {
                \array_push($methods, ...self::applyAdaptations($method, $trait->name, $class));
            }
        }

        return $methods;
    }

    /**
     * @return list<PHPMethod> none if "insteadof" replaces the method, and one more for every alias
     */
    private static function applyAdaptations(PHPMethod $method, string $traitName, BasePHPClass $class): array
    {
        $aliases = [];
        $visibility = '';
        $isReplaced = false;
        foreach ($class->traitAdaptations as $adaptation) {
            if (\strcasecmp($adaptation['method'], $method->name) !== 0) {
                continue;
            }

            if ($adaptation['type'] === 'precedence') {
                $isReplaced = $isReplaced || \in_array($traitName, $adaptation['insteadOf'] ?? [], true);
            } elseif (!\in_array($adaptation['trait'], [null, $traitName], true)) {
                continue;
            } elseif (isset($adaptation['alias'])) {
                $aliases[] = self::adapt($method, $adaptation['alias'], $adaptation['visibility'] ?? '');
            } else {
                $visibility = $adaptation['visibility'] ?? '';
            }
        }

        return $isReplaced ? $aliases : [...$aliases, self::adapt($method, $method->name, $visibility)];
    }

    /**
     * @param ''|'private'|'protected'|'public' $visibility
     */
    private static function adapt(PHPMethod $method, string $name, string $visibility): PHPMethod
    {
        if ($name === $method->name && $visibility === '') {
            return $method;
        }

        $method = clone $method;
        $method->name = $name;
        if ($visibility !== '') {
            $method->access = $visibility;
        }

        return $method;
    }

    /**
     * @param array<string, PHPMethod>    $methods
     * @param array<array-key, PHPMethod> $inherited
     *
     * @return array<string, PHPMethod>
     */
    private static function addMissing(array $methods, array $inherited): array
    {
        // PHP ignores the case of method names.
        $known = \array_change_key_case($methods);
        foreach ($inherited as $method) {
            $key = \strtolower($method->name);
            if (!isset($known[$key])) {
                $known[$key] = $method;
                $methods[$method->name] = $method;
            }
        }

        return $methods;
    }
}
