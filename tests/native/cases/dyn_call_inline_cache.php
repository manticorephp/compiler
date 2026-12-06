<?php
// dynamic calls through the per-site inline cache: $o->$m(), [$o, m], call_user_func, [C, m], "f" / "C::m", $c::$f(), __call, a private method, names rebuilt per call
class A { public int $v = 1; public function f(int $k): int { return $this->v + $k; } public static function s(int $k): int { return 100 + $k; } private function p(): int { return -1; } }
class B extends A { public int $v = 2; public function f(int $k): int { return 10 * $this->v + $k; } }
class C { public function __call(string $n, array $a): string { return "C::$n(" . implode(',', $a) . ")"; } }
function g(int $k): int { return 1000 + $k; }
$objs = [new A(), new B(), new A(), new B()];
$out = [];
$names = ['f', 'F', 'f'];
for ($i = 0; $i < 12; $i++) {
    $o = $objs[$i & 3];
    $m = $names[$i % 3];
    $out[] = $o->$m($i);
    $c = [$o, $m];
    $out[] = $c($i);
    $out[] = call_user_func([$o, 'f'], $i);
    $s = ['A', 's'];
    $out[] = $s($i);
    $fs = ($i & 1) ? 'g' : 'A::s';
    $out[] = $fs($i);
    $cls = ($i & 1) ? 'A' : 'B';
    $fn = 's';
    $out[] = $cls::$fn($i);
    $cc = [new C(), 'zz' . ($i % 2)];
    $out[] = $cc($i);
    try { $p = 'p'; $out[] = $o->$p(); } catch (Error $e) { $out[] = $e->getMessage(); }
}
// a name rebuilt every time (new string each call): must still resolve right
for ($i = 0; $i < 4; $i++) { $nm = str_repeat('f', 1); $out[] = $objs[$i]->$nm(7); $n2 = 'g'; $n2 .= ''; $out[] = $n2(3); }
echo implode(' ', $out), "\n";
