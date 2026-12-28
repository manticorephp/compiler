<?php
// An erased key an expression made (`$a[array_key_first($a)]`) is released after the lookup, and `$r .= x` of a string
// held in a cell local releases the string it replaces.
function mk(int $i): mixed { return $i < 0 ? 1 : str_repeat('k', 40) . $i; }
function first(array $a, int $i): mixed { return $a[array_key_first($a)]; }
function cur(array $a, int $i): mixed { return $a[key($a)]; }
function call(array $a, int $i): mixed { return $a[mk($i)]; }
function coal(array $a, int $i): mixed { return $a[mk($i)] ?? null; }
function none(array $a, int $i): mixed { return empty($a[mk($i)]) ? 1 : 2; }
function lit(array $a, int $i): mixed { return [mk($i) => $i]; }
function app(array $a, int $i): mixed { $s = 'v' . $i; $f = fn() => $s; $m = $f; $r = $m(); $r .= str_repeat('a', 40); $r .= 'b'; $q = $r; $r .= $r; $r .= 'c'; return $q . $r; }
function appThrow(array $a, int $i): mixed { $f = fn() => "w$i"; $m = $f; $r = $m(); $r .= 'q'; try { $r .= strlen($r) > 0 ? throw new Exception("e$i") : ''; } catch (Exception $e) { $r .= $e->getMessage(); $r .= 'z'; } return $r; }
function run(string $f, int $n): string
{
    $r = null;
    for ($i = 0; $i < $n; $i++) { $r = $f([str_repeat('k', 40) . $i => $i, 'o' => [$i]], $i); }
    return json_encode($r);
}
$fs = ['first', 'cur', 'call', 'coal', 'none', 'lit', 'app', 'appThrow'];
foreach ($fs as $f) { run($f, 200); }
foreach ($fs as $f) {
    $m = memory_get_peak_usage();
    echo $f, ' ', run($f, 20000), ' ', memory_get_peak_usage() - $m < 800000 ? 'flat' : 'grows', "\n";
}
