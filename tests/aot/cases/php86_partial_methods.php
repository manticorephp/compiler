<?php
// PHP 8.6 partial application of methods and static methods

function t($s) { echo "$s "; return $s; }
function sig($c) {
    $out = [];
    foreach ((new ReflectionFunction($c))->getParameters() as $p) {
        $out[] = ($p->getType() ? $p->getType() . ' ' : '') . '$' . $p->name
            . ($p->isDefaultValueAvailable() ? '=' . var_export($p->getDefaultValue(), true) : '');
    }
    echo '(', implode(', ', $out), ")\n";
}

class A
{
    const SEP = '+';
    public function __construct(private string $n = 'a') {}
    public function m(string $x, string $y = 'd'): string { return "{$this->n}:$x:$y"; }
    public function join(string $x, string $sep = self::SEP): string { return $x . $sep . $this->n; }
    private function secret(string $x): string { return "secret $x {$this->n}"; }
    public function mk(): Closure { return $this->secret(?); }
    public static function s(string $x, string $y): string { return static::class . " $x$y"; }
    public static function viaStatic(): Closure { return static::s(?, 'lsb'); }
}
class B extends A {}
class P { public function m($a, $b = 1) { echo "P $a $b\n"; } }
class C extends P { public function m($a, $b = 2, $c = 3) { echo "C $a $b $c\n"; } }
function obj(): A { t('obj'); return new A('o'); }
function viaParam(A $o): Closure { return $o->m(y: 'Y', x: ?); }
function viaBase(P $o): void { $o->m(?, ...)(7); }

$p = obj()->m(?, t('bound')); echo "made\n"; echo $p('x'), "\n"; sig($p);
$o = new A('n'); $p = $o->m(?, ...); $o = null; echo $p('x'), " ", $p('x', 'z'), "\n"; sig($p);
echo viaParam(new A('p'))('X'), "\n";
echo (new A('s'))->mk()('!'), "\n";
echo A::s(?, 'b')('a'), "\n";
echo B::viaStatic()('L'), "\n";
$p = (new A('j'))->join(?, ...); echo $p('q'), "\n";
viaBase(new P); viaBase(new C);
try { (new A)->m(?, ?, ?); $q = (new A)->m(1, 2, 3, ?); } catch (ArgumentCountError $e) { echo $e->getMessage(), "\n"; }
function erased($o, $name, $cls) {
    echo $o->m(?, 'u')('e'), "\n";
    echo $o->$name(?)('dyn'), "\n";
    echo $cls::s(?, '2')('1'), "\n";
}
erased(new A('e'), 'm', 'B');
