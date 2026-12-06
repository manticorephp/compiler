<?php
class R { public bool|\Closure $sb = true; public mixed $any = null; }
final class R2 extends R {}
function f(object $r, int $x) {
    if ($r->sb instanceof \Closure) {
        return takes($r->sb, $x);
    }
    return -1;
}
function takes(\Closure $c, int $x): int { return $c($x); }
$a = new R(); $a->sb = fn (int $x): int => $x * 2;
$b = new R2();
$c = new R2(); $c->sb = static fn (int $x): int => $x + 100;
var_dump(f($a, 21), f($b, 1), f($c, 1));
