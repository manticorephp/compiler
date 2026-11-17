<?php
// A destructor that throws while another exception unwinds three frames: both chained, every object and message freed.
final class D { public string $s; public function __construct(int $i) { $this->s = str_repeat('d', 400) . $i; }
    public function __destruct() { throw new RuntimeException('dtor ' . $this->s); } }
final class Q { public string $s; public function __construct(int $i) { $this->s = str_repeat('q', 300) . $i; } }
function c3(int $i): int { $d = new D($i); $q = new Q($i); if ($i >= 0) { throw new LogicException('x' . $i); } return 1; }
function c2(int $i): int { $q = new Q($i); return c3($i) + strlen($q->s); }
function c1(int $i): int { $d = new D($i); return c2($i); }
function run(int $n): int
{
    $c = 0;
    for ($i = 0; $i < $n; $i++) {
        try { c1($i); } catch (RuntimeException $e) { $c += $e->getPrevious() !== null ? 1 : 0; }
        try { $d = new D($i); unset($d); } catch (RuntimeException $e) { $c++; }
    }
    return $c;
}
echo run(2000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
