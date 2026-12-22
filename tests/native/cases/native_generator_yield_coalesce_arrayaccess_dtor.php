<?php
// native: a generator that yields `$o['k'] ?? d` over an ArrayAccess whose offsetGet answers a fresh object leaks it every time.
final class Big { public string $pad; public function __construct() { $this->pad = str_repeat('x', 4096); } }
final class Store implements ArrayAccess {
    public function offsetExists(mixed $o): bool { return true; }
    public function offsetGet(mixed $o): mixed { return new Big; }
    public function offsetSet(mixed $o, mixed $v): void {}
    public function offsetUnset(mixed $o): void {}
}
function g(mixed $o, int $n): Generator { for ($i = 0; $i < $n; $i++) { yield $o['b'] ?? 'g'; } }
function run(mixed $o, int $n): int { $t = 0; foreach (g($o, $n) as $v) { $t += strlen($v->pad); } return $t; }
$s = new Store;
run($s, 200);
$before = memory_get_peak_usage();
run($s, 20000);
echo memory_get_peak_usage() - $before < 4000000 ? "flat\n" : "leak\n";
function h(mixed $o, int $n): Generator { for ($i = 0; $i < $n; $i++) { yield $o['b']; } }
function run2(mixed $o, int $n): int { $t = 0; foreach (h($o, $n) as $v) { $t += strlen($v->pad); } return $t; }
run2($s, 200);
$before = memory_get_peak_usage();
run2($s, 20000);
echo memory_get_peak_usage() - $before < 4000000 ? "flat\n" : "leak\n";
