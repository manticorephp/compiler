<?php
// Native fixed-width buffers (NbufRuntime): every kind's store / load / sign, F32 rounding, BIT words,
// insert / remove / copy / fill / find / reduce over the primitives, clone, ByteBuffer peek / poke, a CELL
// buffer's ownership and a cycle through a Vec / SplFixedArray the collector must follow.
use Manticore\Ds\{Int8Array, Int16Array, Int32Array, Int64Array, UInt8Array, UInt16Array, UInt32Array, UInt64Array,
    Float32Array, Float64Array, BitArray, ByteBuffer, Vec};

foreach ([new Int8Array(3), new Int16Array(3), new Int32Array(3), new Int64Array(3), new UInt8Array(3), new UInt16Array(3), new UInt32Array(3)] as $a) {
    $a[0] = 1; $a[2] = -1 & 0x7f; $a[1] = 100;
    echo get_class($a), ' ', implode(',', $a->toArray()), ' sum ', $a->sum(), ' min ', $a->min(), ' max ', $a->max(), "\n";
}
$i8 = new Int8Array(2); $i8[0] = -128; $i8[1] = 127; echo implode(',', $i8->toArray()), "\n";
$i16 = new Int16Array(2); $i16[0] = -32768; $i16[1] = 32767; echo implode(',', $i16->toArray()), "\n";
$i32 = new Int32Array(9); for ($k = 0; $k < 9; $k++) { $i32[$k] = $k % 2 ? -2147483648 + $k : 2147483647 - $k; }
echo implode(',', $i32->toArray()), "\n";
$u64 = new UInt64Array(3); $u64[0] = 5; $u64[1] = -1; $u64[2] = 7; echo $u64->max(), ' ', $u64->min(), "\n";
$f = new Float32Array(5);
$f[0] = 0.1; $f[1] = 1e39; $f[2] = 1.4e-45; $f[3] = -2.5; $f[4] = 16777217.0;
foreach ($f->toArray() as $v) { var_dump($v); }
$d = new Float64Array(3); $d[0] = 0.1; $d[1] = -0.0; $d[2] = 1e300; var_dump($d->toArray(), $d->sum());
$bits = new BitArray(130); $bits[0] = 1; $bits[64] = 1; $bits[129] = 1; $bits[64] = 0;
echo $bits[0], $bits[1], $bits[64], $bits[129], ' ', count($bits), "\n";
$a = new Int32Array(5); for ($k = 0; $k < 5; $k++) { $a[$k] = $k * 10; }
$a->insert(2, 3); echo implode(',', $a->toArray()), "\n";
$a->remove(0, 2); echo implode(',', $a->toArray()), "\n";
$a->fill(7, 1, 3); echo implode(',', $a->toArray()), ' at ', $a->indexOf(30), "\n";
$b = clone $a; $b[0] = 99; echo $a[0], ' ', $b[0], ' ', $a->equals($b) ? 'eq' : 'ne', "\n";
$a->setSize(2); $a->setSize(4); echo implode(',', $a->toArray()), "\n";
$bb = new ByteBuffer(16);
$bb->setInt32(0, -5); $bb->setUInt16(4, 0xBEEF, true); $bb->setFloat64(8, 3.25);
echo $bb->getInt32(0), ' ', dechex($bb->getUInt16(4, true)), ' ', $bb->getUInt8(4), ' ', $bb->getFloat64(8), "\n";
class D { public function __construct(public string $n) {} public function __destruct() { echo "dtor {$this->n}\n"; } }
$v = new Vec(); $v->push(new D('a')); $v->push(new D('b')); $v->push('s' . count($v));
echo count($v), ' ', $v[2], "\n";
$w = clone $v; unset($v); echo "v gone\n"; unset($w); echo "w gone\n";
final class Node { public ?Vec $kids = null; public ?SplFixedArray $fx = null; public function __destruct() { echo "node dtor\n"; } }
$n = new Node(); $n->kids = new Vec(); $n->kids->push($n); unset($n);
$m = new Node(); $m->fx = new SplFixedArray(1); $m->fx[0] = $m; unset($m);
echo 'collected ', gc_collect_cycles(), "\n";
