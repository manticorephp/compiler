<?php
// @nbe-openssl
// `throw` of a cell (an erased value / `new $cls`), `clone` of a cell, a void `?->` statement
class Park { public array $err = []; }
$park = new Park();
function boom(string $cls): never { throw new $cls('dyn ' . $cls); }
function rethrow_it(Park $p): void { $e = $p->err[1]; unset($p->err[1]); throw $e; }
try { boom('RuntimeException'); } catch (RuntimeException $x) { echo get_class($x), ": ", $x->getMessage(), "\n"; }
$park->err[1] = new LogicException('parked');
try { rethrow_it($park); } catch (LogicException $x) { echo "via local: ", $x->getMessage(), "\n"; }
$park->err[1] = 42;
try { rethrow_it($park); } catch (Error $x) { echo get_class($x), ": ", $x->getMessage(), "\n"; }
$park->err[1] = new ArrayObject([]);
try { rethrow_it($park); } catch (Error $x) { echo get_class($x), ": ", $x->getMessage(), "\n"; }
class P { public int $n = 1; public array $l = []; public function __clone() { $this->n++; } }
class Q { public string $s = 'q'; }
enum E { case A; }
function cl(mixed $o): mixed { return clone $o; }
$p = new P();
$p->l[] = 'a';
$c = cl($p);
$c->l[] = 'b';
echo $p->n, " ", $c->n, " ", count($p->l), " ", count($c->l), "\n";
$q = cl(new Q());
echo get_class($q), " ", $q->s, "\n";
try { cl(5); } catch (Error $x) { echo $x->getMessage(), "\n"; }
try { cl(E::A); } catch (Error $x) { echo $x->getMessage(), "\n"; }
$f = new SplFixedArray(3);
$f[0] = 'x';
$g = clone $f;
$g[0] = 'y';
$g->setSize(1);
echo $f[0], " ", $g[0], " ", $f->getSize(), " ", $g->getSize(), "\n";
class N { public ?N $next = null; public function add(string $s): void { echo "add $s\n"; } }
function ns(?N $n, string $v): void { $n?->add($v); }
ns(new N(), "a");
ns(null, "b");
echo "done\n";
