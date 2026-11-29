<?php
// A Throwable holds the arguments of the frames it left (php trace args, #841): a fresh or a reassigned object argument
// dies with the exception, not with its frame; the catching frame's own locals do not.
class D { function __construct(public string $n) {} function __destruct() { echo "d{$this->n}\n"; } }
function td(D $d): int { throw new \RuntimeException("x"); }
function f2(D $d): int { return td($d); }
try { td(new D('1')); } catch (\RuntimeException $e) {}
echo "caught1\n";
$e = null;
echo "after1\n";
$x = new D('2');
try { f2($x); } catch (\RuntimeException $e) {}
$x = null;
echo "caught2\n";
$e = null;
echo "after2\n";
function mk(): \Throwable { $d = new D('3'); try { td($d); } catch (\Exception $e) { return $e; } return new Exception(); }
$e = mk();
echo "mk\n";
$e = null;
echo "end\n";
