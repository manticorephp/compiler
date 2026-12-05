<?php
// isset() over an element of a constant array releases the array it builds per evaluation
const GLOBAL_OPS = ['add' => true, 'sub' => true, 'mul' => true, 'and' => true];
final class Ops
{
    private const PURE = ['add' => true, 'sub' => true, 'mul' => true, 'and' => true, 'orr' => true, 'eor' => true,
        'lsl' => true, 'lsr' => true, 'asr' => true, 'neg' => true, 'bnot' => true, 'cset' => true];
    public int $n = 0;
    public function pure(string $o): void
    {
        if (isset(self::PURE[$o])) {
            $this->n++;
        }
    }
    public function global(string $o): void
    {
        if (isset(GLOBAL_OPS[$o], self::PURE[$o])) {
            $this->n++;
        }
    }
}
$q = new Ops();
$ops = ['add', 'ldr', 'mul', 'call', 'str'];
$m0 = memory_get_peak_usage();
for ($k = 0; $k < 400000; $k++) {
    $q->pure($ops[$k % 5]);
    $q->global($ops[$k % 5]);
}
$m1 = memory_get_peak_usage();
echo $q->n, ' ', ($m1 - $m0) < 20000000 ? 'flat' : 'grew', "\n";
