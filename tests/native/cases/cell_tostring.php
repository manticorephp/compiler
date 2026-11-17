<?php
class P { public function __construct(public string $n) {} public function __toString(): string { return "P(" . $this->n . ")"; } }
class Q extends P { public function __toString(): string { return "Q:" . $this->n; } }
class NoStr { public int $x = 1; }
class Thrower { public function __toString(): string { throw new RuntimeException("no string"); } }
function pick(int $i): mixed { if ($i === 0) return new P("a"); if ($i === 1) return new Q("b"); if ($i === 2) return 5; return "s"; }
function takes(string $s): string { return "[" . $s . "]"; }
for ($i = 0; $i < 4; $i++) {
    $v = pick($i);
    echo $v, " ", $v . "!", " ", "<$v>", " ", (string)$v, "\n";
}
echo takes(pick(0)), takes(pick(1)), takes(pick(3)), "\n";
$p = new P("typed"); echo $p, " ", $p . "x", " ", "i:$p", "\n";
function strs(mixed $x): string { return "" . $x; }
echo strs(new P("z")), strs(new Q("y")), "\n";
function noStr(mixed $x): void {
    try { echo $x; } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
    try { echo takes($x); } catch (TypeError $e) { echo "TypeError\n"; }
}
noStr(new NoStr());
function thr(mixed $x): void {
    try { echo "a" . $x; } catch (RuntimeException $e) { echo "caught ", $e->getMessage(), "\n"; }
    try { echo takes($x); } catch (RuntimeException $e) { echo "caught2 ", $e->getMessage(), "\n"; }
}
thr(new Thrower());
