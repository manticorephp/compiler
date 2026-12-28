<?php
// A local first used as a by-ref argument and stored only later on another path.
function fill(?array &$m = null): void { $m = ['a', 'b']; }
function set(int &$n): void { $n = 5; }
function items(bool $h): array { if ($h) { fill($m); return [$m[1]]; } $m = [2 => 'x']; return $m; }
function loop(): void { for ($i = 0; $i < 2; $i++) { fill($acc); echo $acc[0], "\n"; $acc = 'str'; echo $acc, "\n"; $acc = null; } }
function skip(?array &$m, bool $do): void { if ($do) { $m = [1]; } }
function maybe(bool $h): void { if ($h) { skip($q, false); var_dump($q); return; } $q = 3; var_dump($q); }
var_dump(items(true), items(false));
loop();
maybe(true);
maybe(false);
