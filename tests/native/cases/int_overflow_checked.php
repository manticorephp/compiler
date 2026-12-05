<?php
// Typed int overflow throws ArithmeticError "Integer overflow" (the LLVM path's checked ops, tests/aot/cases/int_overflow_checked),
// a float sink promotes. The expected output is the LLVM binary's (superset rule: php would answer floats; no php oracle).
function addi(int $a, int $b) { return $a + $b; }
function subi(int $a, int $b) { return $a - $b; }
function muli(int $a, int $b) { return $a * $b; }
function neg(int $a) { return -$a; }
function inc(int $a) { $a++; return $a; }
function dec(int $a) { $a--; return $a; }
function preinc(int $a) { return ++$a; }
function postdec(int $a) { return $a--; }
function compound(int $a) { $a += PHP_INT_MAX; $a += 1; return $a; }
function compmul(int $a) { $a *= 4611686018427387904; return $a; }
function pabs(int $a) { return abs($a); }
function fl(int $a, int $b): float { return $a * $b; }
function fa(int $a): float { return $a + 1; }
function fs(int $a, int $b): float { return $a - $b; }
function takes(float $x) { return $x; }
function fa4(int $a, int $b) { return takes($a * $b); }
function fa2(int $a, int $b) { return (float)($a + $b); }
function show(mixed $r): string { return is_float($r) ? "float " . $r : "int " . $r; }
$M = PHP_INT_MAX; $m = PHP_INT_MIN;
echo 'add: '; try { echo show(addi($M, 1)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'add ok: '; try { echo show(addi($M, 0)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'add neg: '; try { echo show(addi($m, -1)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'sub: '; try { echo show(subi($m, 1)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'sub ok: '; try { echo show(subi($m, 0)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'mul: '; try { echo show(muli($M, 2)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'mul ok: '; try { echo show(muli(3037000499, 3037000499)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'mul big: '; try { echo show(muli(3037000500, 3037000500)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'mul min -1: '; try { echo show(muli($m, -1)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'mul min 1: '; try { echo show(muli($m, 1)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'neg: '; try { echo show(neg($m)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'neg ok: '; try { echo show(neg(5)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'neg max: '; try { echo show(neg($M)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'inc: '; try { echo show(inc($M)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'dec: '; try { echo show(dec($m)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'inc ok: '; try { echo show(inc(5)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'preinc: '; try { echo show(preinc($M)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'postdec: '; try { echo show(postdec($m)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'postdec ok: '; try { echo show(postdec(3)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'compound: '; try { echo show(compound(0)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'compmul: '; try { echo show(compmul(2)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'compmul ok: '; try { echo show(compmul(1)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'abs min: '; try { echo show(pabs($m)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'abs: '; try { echo show(pabs(-7)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'float return mul: '; try { echo show(fl($M, 2)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'float return add: '; try { echo show(fa($M)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'float sub: '; try { echo show(fs($m, 1)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'float ret ok: '; try { echo show(fl(3, 4)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'arg: '; try { echo show(fa4($M, 2)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'cast: '; try { echo show(fa2($M, 1)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo 'cast ok: '; try { echo show(fa2(2, 3)), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$i = $M - 2; $n = 0;
try { for (; $n < 10; $n++) { $i++; } } catch (ArithmeticError $e) { echo "loop ", $n, " ", $i, " ", $e->getMessage(), "\n"; }
