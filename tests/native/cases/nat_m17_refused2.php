<?php
// m17 refusals, second part: `break 2` past an IteratorAggregate loop, nested enum arrays into cells, a cell stored
// into an int-bound global, narrowed reads of cell references, isset after unset of a static, `$o->$n` isset / `??`,
// a postfix step of a by-ref untyped param, a dynamic property by reference, cell|scalar joins.
final class Bag implements IteratorAggregate {
    public function __construct(public string $n) {}
    public function getIterator(): Iterator { return new ArrayIterator([1, 2, 3]); }
    public function __destruct() { echo "free ", $this->n, "\n"; }
}
function brk(): int { $k = 0; for ($j = 0; $j < 3; $j++) { foreach (new Bag('b' . $j) as $v) { $k += $v; if ($v === 2) { break 2; } } } return $k; }
echo brk(), "\n";

enum Suit { case H; case S; }
function show(mixed $v): string { return json_encode($v === null ? null : array_map(fn($r) => array_map(fn($s) => $s->name, $r), $v)); }
echo show([[Suit::H, Suit::S], [Suit::S]]), "\n";

function bump(): int { $GLOBALS['counter'] = $GLOBALS['counter'] + 1; return $GLOBALS['counter']; }
function seen(): int { global $counter; return $counter; }
$counter = 5;
echo bump(), bump(), seen(), "\n";

function f(int &$s): int { static $n = 0; $n++; $s = $n * 10; return $n < 3 ? $n : 0; }
$k = 0; $st = 0;
while (($r = f($st)) > 0) { $k += $r; }
var_dump($k, $r, $st);

function counter(): int { static $n = 0; if (!isset($n)) { return -1; } $n++; if ($n === 2) { unset($n); return -2; } return $n; }
echo counter(), ',', counter(), ',', counter(), ',', counter(), "\n";

class A { public int $pub = 1; protected int $pro = 2; }
function look(object $o, string $n): string { return var_export(isset($o->$n), true) . ':' . var_export($o->$n ?? 'dflt', true); }
echo look(new A(), 'pub'), ' ', look(new A(), 'pro'), ' ', look(new A(), 'nope'), "\n";

$c = fn(&$x) => $x++;
$n = 1; var_dump($c($n), $n);

$inc = function (&$v) { $v = $v . 'z'; };
$std = new stdClass(); $std->p = 'q';
$inc($std->p); $inc($std->p);
echo $std->p, "\n";

function cnt(): int { static $c; if (!isset($c)) { $c = 10; } $c = $c + 1; return $c; }
echo cnt(), ' ', cnt(), "\n";
