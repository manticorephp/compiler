<?php
// A store of an array / string / object into a local held as a cell (a `mixed`, `?array` or erased `array` parameter)
// takes one count, and the local's overwrite or the exit gives it back.
class J { public array $a; public static array $sa = []; function __construct(public string $t) { $this->a = [$t, 'k' => "x$t"]; } }
enum E: string { case A = 'a'; case B = 'b'; }
function mx(int $i): mixed { return $i < 0 ? 5 : [str_repeat('p', 40) . $i]; }
function local(mixed $m, J $j, int $i): mixed { $x = [$j]; $m = $x; return $m; }
function arr(array $m, J $j, int $i): array { $x = ['z' => $j]; $m = $x; return $m; }
function nul(?array $m, J $j, int $i): int { $x = [$j, $i]; $m = $x; return count($m); }
function elem(mixed $m, J $j, int $i): mixed { $x = [[$j], ["e$i"]]; $m = $x[1]; $y = ["s$i", "t$i"]; $m = $y[1]; return $m; }
function sprop(array $m, J $j, int $i): array { J::$sa = ["z$i"]; $m = J::$sa; return $m; }
function chain(mixed $m, J $j, int $i): mixed { $x = $m = ["h$i"]; $y = [$j]; $z = $m = $y; return [$x, $z]; }
function loop(mixed $m, J $j, int $i): mixed { $x = [$i]; for ($q = 0; $q < 3; $q++) { $m = $x; $x = [$m, $q]; } return $m; }
function each(array $m, J $j, int $i): array { foreach ([["f$i"], ["g$i"]] as $e) { $m = $e; } return $m; }
function over(mixed $m, J $j, int $i): mixed { $x = [$j]; $m = $x; $x = [2]; $m = $x; $x = 5; return $m; }
function capt(array $m, J $j, int $i): array { $x = ["c$i"]; $g = fn() => $x; $m = $g(); $m = $x; return $m; }
function caught(mixed $m, J $j, int $i): mixed { $x = [$j]; try { $m = $x; if ($i % 3 === 0) { throw new Exception("e$i"); } } catch (Exception $e) { $m = $x; } return $m; }
function write(mixed $m, J $j, int $i): mixed { $x = [$j]; $m = $x; unset($x); $m[] = "u$i"; return $m; }
function rekey(array $part, J $j, int $i): array { $new = []; foreach ($part as $k => $v) { $new["n$k"] = $v; } $part = $new; return $part; }
function objs(mixed $m, J $j, int $i): mixed { $f = function () use ($j) { return $j->t; }; $m = $f; $r = $m(); $e = E::from($i % 2 ? 'a' : 'b'); $m = $e; $r .= $m->value; $g = (function () use ($j) { yield $j->t; })(); $m = $g; foreach ($m as $v) { $r .= $v; } $o = new J($r); $m = $o; return $m; }
function run(string $f, int $n): string
{
    $r = null;
    for ($i = 0; $i < $n; $i++) { $j = new J(str_repeat('j', 60) . $i); $r = $f(mx($i), $j, $i); }
    return md5(json_encode($r));
}
$fs = ['local', 'arr', 'nul', 'elem', 'sprop', 'chain', 'loop', 'each', 'over', 'capt', 'caught', 'write', 'rekey', 'objs'];
foreach ($fs as $f) { run($f, 200); }
foreach ($fs as $f) {
    $m = memory_get_peak_usage();
    echo $f, ' ', run($f, 20000), ' ', memory_get_peak_usage() - $m < 1000000 ? 'flat' : 'grows', "\n";
}
