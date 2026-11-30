<?php
abstract class KE {}
final class A extends KE { public function __construct(private $c) {} public function getController(): callable { return $this->c; } }
final class B extends KE { public function __construct(private A $a) {} public function getController(): callable { return $this->a->getController(); } }
final class C extends KE {}
final class Ev
{
    private string|array|object|null $controller;
    public function __construct(public readonly KE $e)
    {
        $this->controller = match (true) {
            $e instanceof A => $e->getController(),
            $e instanceof B => $e->getController(),
            default => null,
        };
    }
    public function c(): string|array|object|null { return $this->controller; }
}
$f = fn() => 'x';
var_dump((new Ev(new A('strlen')))->c());
var_dump((new Ev(new B(new A('trim'))))->c());
var_dump((new Ev(new C()))->c());
var_dump((new Ev(new A($f)))->c() instanceof Closure);
