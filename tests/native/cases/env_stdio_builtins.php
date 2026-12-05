<?php
// @nbe-openssl
// getenv / putenv straight to libc's environ, STDOUT / STDERR / a php://stdout handle (libc's FILE*) in program order
// with echo, gettype of a stream, print and
// flush, intval with a base, pow / `**` (int, float, numeric strings, overflow to float), is_a with a literal class,
// a `?Ffi\Ptr` slot and return holding null (superset: no php oracle, the last five
// bools of the expected output are written by hand).
var_dump(getenv('NBE_SURELY_UNSET_VAR'));
var_dump(putenv('NBE_ENV_T=hello world'), getenv('NBE_ENV_T'));
putenv('NBE_ENV_T');
var_dump(getenv('NBE_ENV_T'));
echo "one\n";
fwrite(STDOUT, "two\n");
echo "three\n";
fwrite(STDERR, "to stderr\n");
$so = fopen('php://' . 'stdout', 'w');
echo "x";
fwrite($so, "y\n");
echo "z\n";
var_dump(gettype(STDOUT), gettype($so));
$r = print "four\n";
var_dump($r);
flush();
function iv(mixed $v, int $b): int { return intval($v, $b); }
var_dump(iv("1A", 16), iv("0x1f", 16), iv("0x1A", 0), iv("012", 0), iv("0b101", 0), iv(" -ff", 16), iv("z", 36), iv(12.7, 16), iv("101", 2), intval("42", 10));
function p(int $a, int $b) { return $a ** $b; }
function pm(mixed $a, mixed $b) { return $a ** $b; }
var_dump(p(2, 10), p(2, 64), p(3, 0), p(2, -1), 2.0 ** -2, pow(2, 3), pm("3", 2), pm(1.5, 2), pm("2", "0.5"));
class E extends Exception {}
$e = new E('x');
var_dump(is_a($e, 'Exception'), is_a($e, 'E'), is_a($e, 'LogicException'));
final class Holder { public ?\Ffi\Ptr $p = null; }
function maybe(bool $y): ?\Ffi\Ptr { if ($y) { return int_to_ptr(8); } return null; }
function pick(bool $y): ?\Ffi\Ptr { return $y ? int_to_ptr(16) : null; }
$h = new Holder();
var_dump($h->p === null, maybe(false) === null, maybe(true) === null, pick(false) === null, pick(true) === null);
