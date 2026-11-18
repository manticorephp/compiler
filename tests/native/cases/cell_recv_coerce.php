<?php
// Through a mixed receiver the front end types nothing against the target: property stores and method arguments
// take php's coercion (or its TypeError / ArgumentCountError), per class of the object.
class P
{
    public int $i = 0;
    public string $s = "";
    public bool $b = false;
    public float $f = 0.0;
    public array $a = [];
    public ?string $ns = "x";
    public function take(int $n, string $t = "d"): string { return ($n + 1) . $t; }
    public function flag(bool $b): string { return $b ? "yes" : "no"; }
}

class Q
{
    public array $i = [];
    public function take(string $n): string { return "Q" . $n; }
}

function pick(int $k): mixed { return $k === 0 ? new P() : new Q(); }

$p = pick(0);
$p->i = "42";
$p->s = 17;
$p->b = 3;
$p->f = "1.5";
$p->a = [9];
$p->ns = null;
var_dump($p->i, $p->s, $p->b, $p->f, $p->a, $p->ns);
$x = "7" . "1";
$p->i = $x;
$p->s = 3.5;
var_dump($p->i, $p->s);
var_dump($p->take("5"), $p->take(2, 3), $p->flag(1), $p->flag(0));
try { $p->i = "abc"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $p->a = "abc"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $p->i = [1]; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { $p->take("x" . $x); } catch (\TypeError $e) { echo get_class($e), ": ", explode(", called in", $e->getMessage())[0], "\n"; }
try { $p->take(); } catch (\ArgumentCountError $e) { echo get_class($e), "\n"; }
$q = pick(1);
$q->i = [1, 2];
var_dump(\count($q->i), $q->take(5));
try { $q->i = 5; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
