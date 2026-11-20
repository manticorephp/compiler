<?php
// A private / protected member of a typed receiver from a scope that may not see it: php's Error (functions, the top
// level, an unrelated class); its own class, a subclass (protected) and a bound closure may
class A
{
    private int $p = 1;
    protected int $q = 2;
    private function priv(): string { return 'priv'; }
    protected function prot(): string { return 'prot'; }
    public function other(A $o): string { return $o->priv() . $o->prot() . $o->p . $o->q; }
}
class B extends A
{
    public function viaSub(A $o): string { return $o->prot() . $o->q; }
}
class C
{
    public function peek(A $o): string { return $o->priv(); }
}
function outside(A $a): string { return $a->prot(); }
$a = new A();
foreach ([fn() => $a->priv(), fn() => outside($a), fn() => (new C())->peek($a), fn() => $a->p] as $f) {
    try {
        echo $f(), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
echo $a->other(new A()), ' ', (new B())->viaSub($a), "\n";
echo Closure::bind(fn() => $this->priv() . $this->p, $a, A::class)(), "\n";
class M
{
    private function hidden(): string { return 'hidden'; }
    public function __call(string $n, array $a): string { return 'call:' . $n . count($a); }
}
echo (new M())->hidden(), "\n";
(new M())->hidden(1, 2);
