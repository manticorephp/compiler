<?php
// Reading a typed int[] property through a mixed receiver cellifies a fresh copy of the array that nothing releases.
final class O
{
    /** @param int[] $srcs */
    public function __construct(public readonly array $srcs = []) {}
}
/** @param mixed[] $os */
function joined(array $os): int
{
    $n = 0;
    foreach ($os as $o) {
        $n += \strlen(\implode(',', $o->srcs));
    }
    return $n;
}
$os = [];
for ($i = 0; $i < 1000; $i++) {
    $os[] = new O([$i, $i + 100000, 7]);
}
// (a string once in the list makes its elements mixed)
$os[] = "x";
\array_pop($os);
$n = 0;
$m0 = memory_get_peak_usage();
for ($r = 0; $r < 2000; $r++) {
    $n += joined($os);
}
$mb = (memory_get_peak_usage() - $m0) >> 20;
fwrite(STDERR, "grew {$mb} MB\n");
echo $n, "\n", $mb < 4 ? "flat\n" : "LEAK\n";
