<?php
// PHP 8.6 partial application: bound values are taken at creation, whatever their names are
function two($a, $b) { return "$a$b"; }
class O { private int $k = 1; public function add(int $x): int { return $x + $this->k; }
    public function self(): Closure { return two(?, $this->add(0)); }
    public function mine(): Closure { return $this->add(?); }
    public function pass(): Closure { return describe($this, ?); } }
function describe(object $o, $x) { return get_class($o) . ":$x"; }

$x = 'x'; $p = two($x, ?); $x = 'changed'; echo $p('1'), "\n";
// the bound variable is named like the callee's parameter
$b = 'B'; $p = two(?, $b); echo $p('A'), "\n";
$a = 'A'; $p = two($a, ...); echo $p('z'), "\n";
$p = two($a, ?); $q = two(?, $a); echo $p($p('1')), " ", $q('2'), "\n";
$__u = 'U'; echo two($__u, ?)('v'), "\n";
echo two('lit', ?)(5), " ", two(?, null)(true), "\n";
$o = new O; echo $o->self()('s'), " ", $o->mine()(4), " ", $o->pass()(7), "\n";
$m = $o->add(?); $o = null; echo $m(9), "\n";
$list = [];
foreach (['i', 'j'] as $v) { $list[] = two($v, ?); }
echo $list[0]('0'), $list[1]('1'), "\n";
function inFn($v) { $f = fn() => two($v, ?); return $f()('!'); }
echo inFn('arrow'), "\n";
