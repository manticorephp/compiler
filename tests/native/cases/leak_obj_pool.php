<?php
// Pooled objects: size classes shared by classes of different layouts, a class too big for the pool
// (calloc), objects freed while others of the class live, exceptions; memory stays flat.
final class P1 { public int $a = 7; }
final class P2 { public float $x = 1.5; public ?P1 $o = null; }
final class P2s { public string $s = "s"; public int $n = 3; }
final class Big
{
    public int $a0 = 0; public int $a1 = 1; public int $a2 = 2; public int $a3 = 3; public int $a4 = 4; public int $a5 = 5;
    public int $a6 = 6; public int $a7 = 7; public int $a8 = 8; public int $a9 = 9; public int $b0 = 10; public int $b1 = 11;
    public int $b2 = 12; public int $b3 = 13; public int $b4 = 14; public int $b5 = 15; public int $b6 = 16; public int $b7 = 17;
    public int $b8 = 18; public int $b9 = 19; public int $c0 = 20; public int $c1 = 21; public int $c2 = 22; public int $c3 = 23;
    public int $c4 = 24; public int $c5 = 25; public int $c6 = 26; public int $c7 = 27; public int $c8 = 28; public int $c9 = 29;
    public int $d0 = 30; public int $d1 = 31; public int $d2 = 32; public int $d3 = 33; public int $d4 = 34; public int $d5 = 35;
    public int $d6 = 36; public int $d7 = 37; public int $d8 = 38; public int $d9 = 39; public int $e0 = 40; public int $e1 = 41;
    public int $e2 = 42; public int $e3 = 43; public int $e4 = 44; public int $e5 = 45; public int $e6 = 46; public int $e7 = 47;
    public int $e8 = 48; public int $e9 = 49; public int $f0 = 50; public int $f1 = 51; public int $f2 = 52; public int $f3 = 53;
    public int $f4 = 54; public int $f5 = 55; public int $f6 = 56; public int $f7 = 57; public int $f8 = 58; public int $f9 = 59;
    public int $g0 = 60; public int $g1 = 61; public int $g2 = 62; public int $g3 = 63; public int $g4 = 64;
}

function churn(int $n): int
{
    $t = 0;
    $keep = new P2();
    for ($i = 0; $i < $n; $i++) {
        $a = new P2();
        $a->o = new P1();
        $a->o->a += $i;
        $b = new P2s();
        $b->s = $b->s . $i;
        $big = new Big();
        $big->g4 += $i;
        if ($i % 5 === 0) {
            $keep = $a;
        }
        try {
            if ($i % 7 === 0) {
                throw new RuntimeException("r" . $i);
            }
        } catch (RuntimeException $e) {
            $t += strlen($e->getMessage());
        }
        $t += $a->o->a + strlen($b->s) + $big->g4 + $big->a3 + (int)$keep->x;
    }
    return $t + $keep->o->a;
}

echo churn(100), "\n";
$m1 = memory_get_peak_usage();
echo churn(300000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
