<?php
// A string key written twice while an array is built (a literal's repeated key, a spread over a key already there):
// the replaced element is released.

/** @return array<string, mixed> */
function attrs(int $i): array { return ['width' => str_repeat('w', 200) . $i, 'height' => str_repeat('h', 200) . $i]; }

/** @return array<string, string> */
function strs(int $i): array { return ['width' => str_repeat('w', 200) . $i]; }

function spread(int $i): string { $r = [...attrs($i), ...attrs($i + 1), 'width' => str_repeat('z', 200) . $i]; return substr($r['width'], 199) . count($r); }
function spreadStr(int $i): string { $r = ['width' => 'a', ...strs($i), ...strs($i + 1)]; return substr($r['width'], 199); }
function literal(int $i): string { $r = ['a' => str_repeat('a', 200) . $i, 'a' => str_repeat('b', 200) . $i]; return substr($r['a'], 199); }
function computed(int $i): string { $k = 'k' . ($i % 2); $r = ['k0' => str_repeat('a', 200) . $i, 'k1' => 'x', $k => str_repeat('b', 200) . $i]; return substr($r[$k], 199); }
function nested(int $i): int { $r = [1 => [$i, $i], 2 => [$i], 1 => [$i, $i, $i]]; return count($r[1]) + count($r); }

// a reference in the program: elements may be reference cells
$list = [1, 2];
foreach ($list as &$v) { $v++; }
unset($v);
$x = 'x';
$refs = ['width' => &$x];
$merged = [...$refs, ...attrs(1)];
echo $x, ' ', strlen($merged['width']), ' ', implode(',', $list), "\n";

foreach (['spread', 'spreadStr', 'literal', 'computed', 'nested'] as $f) {
    for ($i = 0; $i < 2000; $i++) { $f($i); }
    $before = memory_get_peak_usage();
    for ($i = 0; $i < 60000; $i++) { $r = $f($i); }
    echo $f, ' ', $r, ' ', memory_get_peak_usage() - $before < 4000000 ? 'flat' : 'grows', "\n";
}
