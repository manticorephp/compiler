<?php
// A frame reached through a dynamic call ($o->$m(), a callable string / array) keeps its call-site line; the hop shows no frame
function where(): string { $t = (new Error(''))->getTrace(); return ($t[1]['function'] ?? '-') . ':' . ($t[1]['line'] ?? '-') . ' ' . ($t[2]['function'] ?? '-') . ':' . ($t[2]['line'] ?? '-'); }
class A { public function render(string $n): string { return where(); } }
function pick(int $i): object { return new A(); }
function f() {
    $m = 'render';
    return pick(0)->$m("y");
}
function g(string $s) { return where(); }
echo f(), "\n";
$m = 'render';
echo pick(0)->$m("q"), "\n";
$cb = 'g';
echo $cb('x'), "\n";
echo call_user_func([new A(), 'render'], 'z'), "\n";
function gen(): \Generator {
    $m = 'render';
    yield pick(0)->$m("y");
}
foreach (gen() as $v) { echo $v, "\n"; }
