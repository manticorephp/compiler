<?php
// A `?array &$x` parameter keeps null apart from [] in both directions.
function setNull(?array &$x): void { $x = null; }
function setArr(?array &$x): void { $x = ['k' => 1, 5]; }
function look(?array &$x): string { return $x === null ? 'null' : 'array(' . count($x) . ')'; }
function grow(?array &$x): void { $x[] = 7; }
function opt(int $n, ?array &$x = null): string { $s = $x === null ? 'null' : json_encode($x); $x = [$n]; return $s; }
function fwd(?array &$x): string { $s = look($x); setNull($x); return $s . '>' . look($x); }
/** @param ?array<string,int> $x */
function typed(?array &$x): int { $n = 0; foreach ($x ?? [] as $k => $v) { $n += $v; } $x = null; return $n; }
interface I { function m(?array &$x): string; }
class A implements I { function m(?array &$x): string { $s = look($x); $x = []; return "A$s"; } }
class B extends A { function m(?array &$x): string { $s = parent::m($x); $x = null; return "B$s"; } }
class P { public ?array $p = null; public array $q = [1]; public $u; public static ?array $s = null; public static array $t = ['z']; }
function gen(?array &$x) { yield $x; $x = null; yield $x; }

$a = [1, 2]; echo look($a), "\n"; setNull($a); var_dump($a); setArr($a); echo json_encode($a), "\n";
$b = null; echo look($b), "\n"; grow($b); echo json_encode($b), "\n";
echo look($undef), ' ', json_encode($undef), "\n";
echo opt(1), ' ', opt(2, $c), ' ', opt(3, $c), ' ', json_encode($c), "\n";
$d = ['x' => 1]; echo fwd($d), ' ', json_encode($d), "\n";
$t = ['a' => 2, 'b' => 3]; echo typed($t), ' ', json_encode($t), "\n";
foreach ([new A, new B] as $o) { $e = [1]; echo $o->m($e), ' ', json_encode($e), ' '; $e = null; echo $o->m($e), ' ', json_encode($e), "\n"; }
$p = new P; echo look($p->p), look($p->q), look($p->u), look(P::$s), look(P::$t), "\n";
grow($p->p); setNull($p->u); setArr(P::$s); echo json_encode([$p->p, $p->u, P::$s]), "\n";
$arr = ['n' => null, 'l' => [1, 2]]; echo look($arr['n']), look($arr['l']), look($arr['new']), "\n";
setArr($arr['n']); setNull($arr['l']); echo json_encode($arr), "\n";
$lists = [[1], [2, 3]]; echo look($lists[1]), "\n"; setNull($lists[0]); echo json_encode($lists), "\n";
foreach ([5, 'str'] as $bad) { try { look($bad); } catch (TypeError $x) { echo preg_replace('/, called.*/', '', $x->getMessage()), "\n"; } }
$f = 'setNull'; $g = [9]; $f($g); var_dump($g);
$h = function (?array &$x): void { $x = $x === null ? [] : null; }; $i = null; $h($i); echo json_encode($i); $h($i); echo json_encode($i), "\n";
$j = [3]; foreach (gen($j) as $v) { echo json_encode($v), ' '; } echo json_encode($j), "\n";
$k = [1]; $l = &$k; setNull($l); var_dump($k);
function loop(): void { $r = [1, 2, 3]; while ($r !== null) { array_pop($r); if (count($r) === 0) { setNull($r); } } echo json_encode($r), "\n"; }
loop();
for ($i = 0, $m0 = 0; $i < 20000; $i++) { $w = [$i, 'x' . $i]; setNull($w); setArr($w); fwd($w); if ($i === 1000) { $m0 = memory_get_usage(); } }
echo memory_get_usage() - $m0 < 200000 ? 'flat' : 'leak', "\n";
setArr(P::$t); grow(P::$t); echo json_encode(P::$t), "\n";
class T { /** @var int[] */ public static array $n = [1, 2]; public static int $i = 4; public static ?string $s = 'q';
  static function add(mixed &$x): void { if (is_array($x)) { $x[] = 3; } elseif (is_int($x)) { $x++; } else { $x .= 'r'; } }
  static function run(): void { self::add(self::$n); self::add(self::$i); self::add(self::$s); echo array_sum(self::$n), ' ', self::$i, ' ', self::$s, "\n"; } }
T::run(); T::run();
