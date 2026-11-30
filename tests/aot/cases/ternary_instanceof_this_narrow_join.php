<?php
trait AddT
{
    protected string $name = '';
    public function add(string $name): Rt
    {
        $parent = $this instanceof Coll ? $this : ($this instanceof Rt ? $this->parentConfigurator : null);
        return new Rt($this->name . $name, $parent);
    }
}
class Coll { use AddT; public function __destruct() {} }
class Rt
{
    use AddT;
    public function __construct(string $name = '', protected ?Coll $parentConfigurator = null) { $this->name = $name; }
    public function p(): ?Coll { return $this->parentConfigurator; }
}
var_dump((new Coll())->add('a')->p() instanceof Coll);
var_dump((new Rt('x', new Coll()))->add('b')->p() instanceof Coll);
var_dump((new Rt())->add('c')->p());
