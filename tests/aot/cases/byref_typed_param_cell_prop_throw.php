<?php
// A by-reference callee that throws keeps its write: the scratch copy goes back on the throw edge too.
class O { public $m; public $n; public string $s = ""; public array $arr = []; public int $i = 1; }
function thr(string &$s): void { $s = str_repeat("y", 8); throw new Exception("x"); }
function thri(int &$i): void { $i = 42; throw new Exception("x"); }
function thrm(mixed &$v): void { $v = str_repeat("z", 8); throw new Exception("x"); }
function thra(array &$a): void { $a[] = "n"; throw new Exception("x"); }
class T { function __construct(string &$s, bool $t = true) { $s = str_repeat("c", 8); if ($t) throw new Exception("x"); }
  function m(string &$s, int $k = 0): void { $s = str_repeat("d", 8); throw new Exception("x"); }
  static function sm(string &$s): void { $s = str_repeat("e", 8); throw new Exception("x"); } }
function f(O $o): void {
  $o->m = str_repeat("m", 8); try { thr($o->m); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $o->m, "\n";
  $o->m = str_repeat("m", 8); try { new T($o->m); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $o->m, "\n";
  $t = null; $q = "q"; $o->m = str_repeat("m", 8); try { new T($q); } catch (Exception $e) {} echo $q, "\n";
  $o->n = 5; try { thri($o->n); } catch (Exception $e) {} echo $o->n, "\n";
  try { thrm($o->s); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $o->s, "\n";
  try { thrm($o->i); } catch (Throwable $e) {} 
  $o->m = []; try { thra($o->m); } catch (Exception $e) {} echo implode(",", $o->m), "\n";
  $a = ["x" => str_repeat("a", 8)]; try { thr($a["x"]); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $a["x"], "\n";
  $x = [str_repeat("m", 8), 1]; try { thr($x[0]); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $x[0], "\n";
}
function g(O $o, T $t): void {
  $o->m = str_repeat("m", 8); try { $t->m($o->m); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $o->m, "\n";
  $o->m = str_repeat("m", 8); try { T::sm($o->m); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $o->m, "\n";
  $f = 'thr'; $o->m = str_repeat("m", 8); try { $f($o->m); } catch (Exception $e) {} $k = str_repeat("k", 8); echo $o->m, "\n";
}
f(new O);
$q = "q"; try { $t = new T($q); } catch (Exception $e) {}
$z = "z"; $r = new T($z, false);
g(new O, $r);
