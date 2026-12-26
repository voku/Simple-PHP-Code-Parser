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
     * The same trait or interface can be reached in many ways, and broken code can extend itself.
     *
     * @var \WeakMap<BasePHPClass, array<string, PHPMethod>>
     */
    private \WeakMap $methods;

    /**
     * @var \WeakMap<BasePHPClass, array<string, PHPMethod>>
     */
    private \WeakMap $privateMethodsOfParents;

    public function __construct(private readonly ParserContainer $parserContainer)
    {
        $this->methods = new \WeakMap();
        $this->privateMethodsOfParents = new \WeakMap();
    }

    /**
     * @return array<string, PHPMethod>
     */
    public function find(BasePHPClass $class): array
    {
        return \array_diff_key($this->findWithPrivate($class), $this->privateMethodsOfParents[$class] ?? []);
    }

    /**
     * Private methods of a parent class are not inherited, but they still implement the abstract methods of a trait.
     *
     * @return array<string, PHPMethod>
     */
    private function findWithPrivate(BasePHPClass $class): array
    {
        if (isset($this->methods[$class])) {
            return $this->methods[$class];
        }

        // A class-like that extends itself finds this instead of looking again.
        $this->methods[$class] = [];

        $traitMethods = $this->findInTraits($class);
        $methods = self::addMissing(
            $class->methods,
            \array_filter($traitMethods, static fn (PHPMethod $method): bool => $method->is_abstract !== true)
        );

        $parentClass = $class instanceof PHPClass && $class->parentClass !== null
            ? $this->parserContainer->getClass($class->parentClass)
            : null;
        if ($parentClass !== null) {
            $ownMethods = $methods;
            $methods = self::addMissing($ownMethods, $this->findWithPrivate($parentClass));
            $this->privateMethodsOfParents[$class] = \array_filter(
                \array_diff_key($methods, $ownMethods),
                static fn (PHPMethod $method): bool => $method->access === 'private'
            );
        }

        // An abstract method of a trait does not replace the implementation of the parent class.
        $methods = self::addMissing($methods, $traitMethods);

        $interfaceNames = match (true) {
            $class instanceof PHPClass, $class instanceof PHPEnum => $class->interfaces,
            $class instanceof PHPInterface => $class->parentInterfaces,
            default => [],
        };
        foreach ($interfaceNames as $interfaceName) {
            $interface = $this->parserContainer->getInterface($interfaceName);
            if ($interface !== null) {
                $methods = self::addMissing($methods, $this->findWithPrivate($interface));
            }
        }

        return $this->methods[$class] = $methods;
    }

    /**
     * @return list<PHPMethod>
     */
    private function findInTraits(BasePHPClass $class): array
    {
        $methods = [];
        foreach ($class->traitUses as $traitName) {
            $trait = $this->parserContainer->getTrait($traitName);
            if ($trait === null) {
                continue;
            }

            foreach ($this->findWithPrivate($trait) as $method) {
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
        $isFinal = false;
        $isReplaced = false;
        foreach ($class->traitAdaptations as $adaptation) {
            if (\strcasecmp($adaptation['method'], $method->name) !== 0) {
                continue;
            }

            if ($adaptation['type'] === 'precedence') {
                $isReplaced = $isReplaced || \in_array(\strtolower($traitName), \array_map('strtolower', $adaptation['insteadOf'] ?? []), true);
            } elseif ($adaptation['trait'] !== null && \strcasecmp($adaptation['trait'], $traitName) !== 0) {
                continue;
            } elseif (isset($adaptation['alias'])) {
                $aliases[] = self::adapt($method, $adaptation['alias'], $adaptation['visibility'] ?? '', isset($adaptation['isFinal']));
            } else {
                $visibility = ($adaptation['visibility'] ?? '') ?: $visibility;
                $isFinal = $isFinal || isset($adaptation['isFinal']);
            }
        }

        return $isReplaced ? $aliases : [...$aliases, self::adapt($method, $method->name, $visibility, $isFinal)];
    }

    /**
     * @param ''|'private'|'protected'|'public' $visibility
     */
    private static function adapt(PHPMethod $method, string $name, string $visibility, bool $isFinal): PHPMethod
    {
        if ($name === $method->name && $visibility === '' && !$isFinal) {
            return $method;
        }

        $method = clone $method;
        $method->name = $name;
        if ($visibility !== '') {
            $method->access = $visibility;
        }
        if ($isFinal) {
            $method->is_final = true;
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
