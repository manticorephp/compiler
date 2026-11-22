<?php
final class Reg { private static array $h = []; private static ?ArrayObject $m = null;
  public static function get(string $k) { return self::$h[$k] ?? (self::$h[$k] = fn() => $k . '!'); }
  public static function map() { return self::$m ??= new ArrayObject([1, 2]); } }
echo Reg::get('a')(), Reg::get('a')(), count(Reg::map()), count(Reg::map()), "\n";
function un(array $a, $b) { return $a + $b; }
var_dump(un([1, 'x' => 'y'], [5, 6, 'z' => 1.5]));
final class Box { public function __construct(public string $s, public array $l = []) {} }
function mk(string $s): Box { return new Box($s, [$s]); }
echo mk('fresh')->s, ' ', count(mk('q')->l), "\n";
function elv(string $a, array $b) { return [$a ?: 'empty', $b ?: ['none']]; }
var_dump(elv('', []), elv('0', [1]), elv(str_repeat('ab', 2), [2]));
class Node { public ?Node $next = null; public int $v = 1; public string $l = 'n'; }
$n = new Node();
var_dump($n->next->v ?? -1, $n->next->next->l ?? 'none', $n->next->v ?? 'def');
$n->next = new Node(); $n->next->v = 7;
var_dump($n->next->v ?? -1, $n->next->next->v ?? -9);
final class AA implements ArrayAccess { private array $d = ['a' => 1, 'n' => null];
  public function offsetExists($k): bool { echo "E($k)"; return array_key_exists($k, $this->d); }
  public function offsetGet($k): mixed { echo "G($k)"; return $this->d[$k]; }
  public function offsetSet($k, $v): void { $this->d[$k] = $v; } public function offsetUnset($k): void {} }
$o = new AA();
var_dump($o['a'] ?? 0, $o['n'] ?? 'nul', $o['zz'] ?? 'miss');
$s = ['j' => 0]; $s['me'] = $s; $s['j'] = 1; echo json_encode($s), "\n";
function inv(array $fs) { $r = []; foreach ($fs as $f) { if ($f instanceof Closure) { $r[] = $f(2); $g = $f->bindTo(null); $r[] = $g(3); } } return $r; }
var_dump(inv([fn($x) => $x * 10, 'no']));
class P { public array $c = []; }
function bump(mixed $p, string $k) { $p->c[$k] = 5; return $p->c[$k] += 1; }
var_dump(bump(new P(), 'a'));
