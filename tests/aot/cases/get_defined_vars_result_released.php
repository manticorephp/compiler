<?php
// A used get_defined_vars() result is released: nothing it lists outlives the function.
class A { public static int $n = 0; public function __destruct() { A::$n++; } }
function arg(array $rels): void { foreach ($rels as $value) { array_key_exists('x', get_defined_vars()); } }
function stored(array $rels): void { foreach ($rels as $value) { $v = get_defined_vars(); unset($v); } }
function counted(A $value): int { return count(get_defined_vars()); }
function returned(A $value): array { return get_defined_vars(); }
function run(string $name, Closure $body): void { A::$n = 0; for ($i = 0; $i < 10; $i++) { $body(); } echo "$name ", A::$n, "\n"; }
run('arg', fn () => arg(['k' => new A()]));
run('stored', fn () => stored(['k' => new A()]));
run('counted', fn () => counted(new A()));
run('returned', function () { $r = returned(new A()); });
