<?php

declare(strict_types=1);

namespace voku\tests\DeclarationDiscoveryFixture;

class ReflectedDefault extends \ArrayObject
{
    public function own($x = 1)
    {
    }
}

interface RootInterface
{
    public function root();
}
interface LeftInterface extends RootInterface
{
    public function left();
}
interface RightInterface extends RootInterface
{
    public static function right();
}
interface BothInterface extends LeftInterface, RightInterface
{
}

trait Inner
{
    private function inner()
    {
    }
    public function shared()
    {
    }
}
trait Outer
{
    use Inner { inner as protected innerAlias; }
    public static function outer()
    {
    }
    abstract public function fromParent();
    abstract public function required();
}
trait Other
{
    public function shared()
    {
    }
    public function outer()
    {
    }
    public function Mixed_Case()
    {
    }
    protected function hidden()
    {
    }
}

class Base
{
    private function secret()
    {
    }
    protected function visible()
    {
    }
    public function fromParent()
    {
    }
    public function overridden()
    {
    }
    public function outer()
    {
    }
}
abstract class Middle extends Base implements BothInterface
{
    use Outer, Other {
        Outer::shared insteadof OTHER;
        Other::outer insteadof Outer;
        Other::shared as protected otherShared;
        Mixed_Case as mixedAlias;
        hidden as public;
        Outer::outer as private staticOuter;
    }
    public function OVERRIDDEN()
    {
    }
    public function required()
    {
    }
}
abstract class Leaf extends Middle implements RootInterface
{
    use Other { other::hidden as public; }
    public function mixed_case()
    {
    }
    public function left()
    {
    }
}
trait AbstractSecret
{
    abstract public function secret();
    abstract public function unknown();
}
abstract class PrivateParent extends Middle
{
    use AbstractSecret;
}
enum Suit implements BothInterface
{
    use Other;
    case Hearts;
    public function root()
    {
    }
    public function left()
    {
    }
    public static function right()
    {
    }
}
