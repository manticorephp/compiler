<?php
class A {
  public function m(
    /** one */ int $a,
    int /** two */ $b = 1,
    $c /** three */ = 2,
    /** four */ $d = 3,
    /** five */ $e = 4,
    $f = 5, /** six */
    $g = 6,
    /** s1 */ /** s2 */ $h = 7,
    // x
    /* y */ $i = 1,
  ) {}
  public function __construct(/** p */ public int $p = 0) {}
}
function f(/** fn */ $x) {}
foreach ([['A','m'],['A','__construct']] as [$c,$m]) foreach ((new ReflectionMethod($c,$m))->getParameters() as $p) { echo $p->getName(), ' '; var_dump($p->getDocComment()); echo $p, "\n"; }
var_dump((new ReflectionFunction('f'))->getParameters()[0]->getDocComment());
$cl = function(/** cl */ $y) {};
var_dump((new ReflectionFunction($cl))->getParameters()[0]->getDocComment());
function g($a /** a */, $b /** b */ = 1, $c = /** c */ 2, $d = 3 /** d */, $e = 4, /** x */ $g = 1 + /** y */ 2, $h /** h */) {}
foreach ((new ReflectionFunction('g'))->getParameters() as $p) { echo $p->name, ' '; var_dump($p->getDocComment()); }
function k(/** a */ int /** b */ $x, int & /** c */ $y, /** d */ int /** e */ ...$z) {}
foreach ((new ReflectionFunction('k'))->getParameters() as $p) var_dump($p->getDocComment());
