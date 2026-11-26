<?php
// A bare cell argument (natively, array_pop of a list of arrays) into a docblock `array<string, int>` param keeps the
// claim: the recursive group stays typed, each recorded state shares its caller's buffer (no per-call converted copy),
// and a null at the claimed param is php's TypeError.
final class Walk
{
    /** @var array<int, array<string, int>> */
    private array $acc = [];
    /** @var array<int, array<string, int>> */
    public array $before = [];

    /**
     * @param int[] $ds
     * @param array<string, int> $s
     * @return array<string, int>
     */
    public function seq(array $ds, array $s): array
    {
        foreach ($ds as $d) { $s = $this->expr($d, $s); }
        return $s;
    }

    /**
     * @param array<string, int> $s
     * @return array<string, int>
     */
    public function expr(int $d, array $s): array
    {
        $this->before[] = $s;
        if ($d <= 0) { return $s; }
        $this->acc[] = $s;
        $t = $this->seq([$d - 1], $s);
        $c = \array_pop($this->acc);
        $cin = $d % 2 === 0 ? $c : $t;
        return $this->seq([$d - 1 > 0 ? 0 : -1], $cin);
    }

    /** @return array<string, int>|null */
    public function popped(): ?array { return \array_pop($this->acc); }
}

$s = [];
for ($i = 0; $i < 5000; $i++) { $s['k' . $i] = $i; }
$w = new Walk();
$m0 = memory_get_peak_usage();
$r = $w->expr(1000, $s);
$grew = memory_get_peak_usage() - $m0;
echo count($r), ' ', $r['k4999'], ' ', count($w->before), "\n";
echo $grew < 64 * 1024 * 1024 ? "flat\n" : "grew " . intdiv($grew, 1048576) . " MB\n";
try {
    $w->seq([1], $w->popped());
} catch (TypeError $e) {
    echo "TypeError\n";
}
