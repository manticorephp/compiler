<?php
// `??` forms: a never-null int, a proved-null left, a typed property, a cell left into a typed result
class Bag { public int $n = 3; public float $f = 2.5; public ?string $s = null; public int $u; }
$a = 0;
$b = $a ?? 99;
echo $b, ",", 0 ?? 7, "\n";
$o = new Bag();
$x = $o->n ?? 99;
$y = $o->u ?? 42;
$z = $o->s ?? "dflt";
var_dump($x, $y, $z, $o->f ?? 1.0);
$store = null;
echo $store ?? "memo", "\n";
$arr = ["k" => null];
var_dump($arr["k"] ?? "d", isset($arr["k"]));
function view(mixed $title): string { return $title ?? "untitled"; }
echo view(null), " ", view("T"), "\n";
function cnt(mixed $r): int { return count($r ?? []); }
echo cnt(null), " ", cnt([1, 2]), "\n";
function num(mixed $m): int { $v = $m ?? 5; return $v + 1; }
echo num(null), " ", num(10), "\n";
class W {
    public bool $gone = false;
    public function last(): ?Exception { return $this->gone ? new LogicException("last") : null; }
    public function fail(): Exception { return new RuntimeException("gone away"); }
    public function send(): void { throw $this->last() ?? $this->fail(); }
}
$w = new W();
try { $w->send(); } catch (Exception $e) { echo get_class($e), " ", $e->getMessage(), "\n"; }
$w->gone = true;
try { $w->send(); } catch (Exception $e) { echo get_class($e), " ", $e->getMessage(), "\n"; }
