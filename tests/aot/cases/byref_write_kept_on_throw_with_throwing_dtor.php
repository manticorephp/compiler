<?php
// what a by-reference argument was given before the callee threw stays, in a program whose destructors may throw too
class D { public function __construct(private int $n) {} public function __destruct() { if ($this->n > 0) { throw new LogicException("dtor"); } } }
class O { public string $t = "t"; }
function thr(string &$s): void { $s = "yy" . $s; throw new Exception("x"); }
function thrErased($e, string $n) { try { thr($e->$n); } catch (Exception $x) { echo $x->getMessage(), ' '; } echo $e->$n, "\n"; }
thrErased(new O, 't');
$q = "s"; try { thr($q); } catch (Exception $x) {} echo $q, "\n";
$q = ["s"]; try { thr($q[0]); } catch (Exception $x) {} echo $q[0], "\n";
try { new D($argc); echo "no\n"; } catch (LogicException $e) { echo $e->getMessage(), "\n"; }
