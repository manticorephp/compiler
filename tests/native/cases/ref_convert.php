<?php
// M6.10: a by-ref argument whose slot holds the other representation (cell ⇄ typed): a scratch slot in the
// param's class, written back on both edges of the call.

function mx(mixed $x): mixed { return $x; }
function inc(&$n) { $n++; }
function app(&$s) { $s .= "!"; }
function push(&$a) { $a[] = count($a); }
function bumpInt(int &$n): void { $n += 10; }
function upStr(string &$s): void { $s = strtoupper($s); }
function addArr(array &$a): void { $a[] = 'x'; }
function maybe(bool $do, ?array &$out): void { if ($do) { $out = [1, 2]; } }
function emptyOut(?array &$out): void { $out = []; }
function wThrow(int &$n): void { $n = 77; throw new RuntimeException('boom'); }

// typed elements into an untyped (cell) param
$v = [1, 2, 3];
inc($v[1]);
echo implode(',', $v), "\n";
$s = ['a', 'b'];
app($s[0]);
echo implode(',', $s), "\n";

// a cell local (two kinds share it) into typed params
$c = mx(5);
bumpInt($c);
var_dump($c);
$d = mx("abc");
upStr($d);
var_dump($d);
$e = mx([1]);
addArr($e);
var_dump($e);

// out-params: never written stays null, written / emptied takes the value
maybe(false, $u1); var_dump($u1);
maybe(true, $u2); var_dump($u2);
emptyOut($u3); var_dump($u3);

// #[RefOut] stdlib params handed a null cell
$r = preg_replace('/a/', 'b', 'banana', -1, $cnt); var_dump($r, $cnt);
$r = preg_replace('/z/', 'b', 'banana', -1, $cnt2); var_dump($cnt2);
preg_match('/(n)a/', 'banana', $m); var_dump($m);
preg_match('/q/', 'banana', $m2); var_dump($m2);

// a missing element into a non-nullable typed param: php's TypeError, the key vivified
$z = [mx(1)];
try { bumpInt($z[3]); } catch (TypeError $t) { echo get_class($t), ': ', $t->getMessage() !== '' ? 'msg' : '', "\n"; }
var_dump(array_key_exists(3, $z));
$y = [1];
try { bumpInt($y[2]); echo "no error\n"; } catch (TypeError $t) { echo $t->getMessage(), "\n"; }

// the write before a throw lands
$w = mx(1);
try { wThrow($w); } catch (RuntimeException $x) { echo $x->getMessage(), "\n"; }
var_dump($w);

// a by-value param the front end widens to a cell
function toInt(string &$c): void { $c = 7; }
function retype(string $p): void { toInt($p); var_dump($p); }
retype('zz');
function toStrI(int &$c): void { $c = "s$c"; }
function retypeI(int $p): void { toStrI($p); var_dump($p); }
retypeI(4);
function toStrF(float &$c): void { $c = "f$c"; }
function retypeF(float $p): void { $q = $p; toStrF($p); var_dump($p, $q); }
retypeF(1.5);

// leak check: every shape 200k times
function loop(int $n): void {
    for ($i = 0; $i < $n; $i++) {
        $a = ['p' . $i, 'q'];
        app($a[0]);
        $c = mx('v' . $i);
        upStr($c);
        $e = mx(['k' . $i]);
        addArr($e);
        maybe(($i & 1) === 0, $o);
        unset($o);
        preg_match('/(\d)/', 'x' . $i, $mm);
        retypeQ("r" . $i);
    }
}
function retypeQ(string $p): string { toInt($p); return gettype($p); }
loop(1000);
$base = memory_get_peak_usage();
loop(200000);
echo memory_get_peak_usage() - $base < 2000000 ? "flat\n" : "grew\n";
