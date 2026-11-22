<?php
// @nbe-check
// Cycle collector: cycles through closure captures (by value, by reference, $this) and Closure-typed / untyped slots.
class Req { public ?Closure $f = null; public $any; public string $name = 'r'; }
function byValue(): void { $r = new Req(); $r->f = function () use ($r) { return $r->name; }; }
function viaUntyped(): void { $r = new Req(); $r->any = fn () => $r; }
function selfRef(): void { $f = function () use (&$f) { return 1; }; }
class Holder { public ?Closure $cb = null; public string $v = 'h'; public function arm(): void { $this->cb = function () { return $this->v; }; } }
function bound(): void { $h = new Holder(); $h->arm(); }
function walk(int $n): int {
    $f = function (int $k) use (&$f): int { return $k > 0 ? 1 + $f($k - 1) : 0; };
    return $f($n);
}
for ($i = 0; $i < 3; $i++) { byValue(); }
echo 'value=', gc_collect_cycles(), "\n";
for ($i = 0; $i < 3; $i++) { viaUntyped(); }
echo 'untyped=', gc_collect_cycles(), "\n";
for ($i = 0; $i < 3; $i++) { selfRef(); }
echo 'byref=', gc_collect_cycles(), "\n";
for ($i = 0; $i < 3; $i++) { bound(); }
echo 'bound=', gc_collect_cycles(), "\n";
$live = new Req(); $live->f = function () use ($live) { return $live->name . '!'; };
$other = new Req(); $other->f = $live->f;
unset($live);
gc_collect_cycles();
echo ($other->f)(), "\n";
$n = 0; $m0 = memory_get_peak_usage();
for ($i = 0; $i < 100000; $i++) { $n += walk(1); if ($i % 1000 === 0) { gc_collect_cycles(); } }
echo $n === 100000 && memory_get_peak_usage() - $m0 < 4 << 20 ? "flat\n" : "LEAK\n";
