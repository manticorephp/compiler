<?php
// An array conditional (ternary, ??, ?:, match) hands its consumer a +1 on every arm; each consumer gives it back once.
class O { public array $p = []; public static array $s = []; public ?array $q = null; /** @var array<string,string> */ public array $m = []; }
function mk(int $i): array { return ["k$i" => "v$i", 'z' => 'y']; }
/** @return array<string,string> */ function ms(int $i): array { return ["k$i" => "v$i", 'z' => 'y']; }
function f_push(int $n, bool $r) { $o = new O; for ($i=0;$i<$n;$i++) { $o->p[] = $r ? ["a$i", $i, true] : ["b$i", $i]; $o->p = []; } }
function f_prop(int $n, bool $r) { $o = new O; for ($i=0;$i<$n;$i++) { $o->p = $r ? ["a$i", $i, true] : ["b$i"]; $o->q = $o->q ?? mk($i); $o->q = null; } }
function f_static(int $n, bool $r) { for ($i=0;$i<$n;$i++) { O::$s = $r ? ["a$i", $i, true] : ["b$i"]; } }
function f_count(int $n, bool $r) { $t=0; for ($i=0;$i<$n;$i++) { $t += count($r ? ["a$i", 2] : ["b$i"]); if ($r ? ["a$i"] : []) $t++; } return $t; }
function f_fe(int $n, bool $r) { $t=0; for ($i=0;$i<$n;$i++) { foreach ($r ? ["a$i", "c"] : ["b$i"] as $x) $t += strlen($x); } return $t; }
function f_idx(int $n, bool $r) { $t=0; for ($i=0;$i<$n;$i++) { $t += strlen(($r ? ms($i) : ["z" => "b$i"])['z']); $t += strlen(($r ? ms($i) : ["z" => "b$i"])['zz'] ?? 'dd'); $t += isset(($r ? mk($i) : ["z" => "b$i"])['z']) ? 1 : 0; } return $t; }
function f_nul(int $n, bool $r) { $t=0; for ($i=0;$i<$n;$i++) { if (($r ? ms($i) : ["b$i"]) !== null) $t++; } return $t; }
function f_match(int $n, bool $r) { $o = new O; for ($i=0;$i<$n;$i++) { $o->p[] = match ($i % 3) { 0 => ["a$i"], 1 => mk($i), default => $o->q ?? ["q$i"] }; $o->p = []; } }
function f_coal(int $n, bool $r) { $o = new O; for ($i=0;$i<$n;$i++) { $l = []; $l[] = $o->q ?? ["x$i"]; $l['k'] = $o->m ?: ms($i); $a = ['q' => $r ? ["a$i"] : [1]]; } }
function f_inv(int $n, bool $r) { $f = fn(int $i): array => ["a$i"]; $o = new O; for ($i=0;$i<$n;$i++) { $o->p[] = $f($i); $o->p = $r ? $f($i) : []; $c = count($f($i)); foreach ($f($i) as $x) {} $l = [$f($i)]; } }
function f_union(int $n, bool $r) { for ($i=0;$i<$n;$i++) { $x = ($r ? mk($i) : ['b' => "$i"]) + ['c' => "d$i"]; $y = ($r ? mk($i) : ['b' => "$i"]) === $x; $j = json_encode($r ? mk($i) : ["a$i"]); } }
function f_ret(int $n, bool $r) { for ($i=0;$i<$n;$i++) { $a = g($i, $r); $b = h($i, $r); [$c, $d] = $r ? ["a$i", "b$i"] : ["c", "d$i"]; $e = [...($r ? ["a$i"] : ["b$i", 2]), 3]; } }
function g(int $i, bool $r): array { return $r ? ["a$i"] : mk($i); }
/** @return array<string,string> */ function h(int $i, bool $r): array { return $r ? ms($i) : ['a' => "a$i"]; }
function f_gen(int $n, bool $r) { $g = (function () use ($n, $r) { for ($i=0;$i<$n;$i++) yield $r ? ["a$i"] : mk($i); })(); $t = 0; foreach ($g as $x) $t += count($x); return $t; }
function f_clo(int $n, bool $r) { for ($i=0;$i<$n;$i++) { $x = $r ? ["a$i"] : [$i]; $f = function() use ($x) { return count($x); }; $f(); $o = (object)($r ? mk($i) : ['a' => "$i"]); } }
foreach (['push', 'prop', 'static', 'count', 'fe', 'idx', 'nul', 'match', 'coal', 'inv', 'union', 'ret', 'gen', 'clo'] as $t) {
    $f = 'f_' . $t;
    $r = [$f(300, true), $f(300, false)];
    $m = memory_get_peak_usage();
    $f(30000, true);
    $f(30000, false);
    echo $t, ' ', json_encode($r), ' ', memory_get_peak_usage() - $m < 1500000 ? 'flat' : 'LEAK ' . (memory_get_peak_usage() - $m), "\n";
}
