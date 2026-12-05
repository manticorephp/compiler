<?php
// A cell-element array stored into a typed-element local (`/** @var string[] $t */ $t = mixed()`) is converted, not reinterpreted.

/** @return array<int, mixed> */
function mkc(int $i): array
{
    return [str_repeat('c', 10) . $i, "x"];
}

function back(int $i): int
{
    /** @var string[] $t */
    $t = mkc($i);
    return strlen($t[0]) + strlen($t[1]);
}

echo back(1), "\n";
$m0 = memory_get_peak_usage();
$n = 0;
for ($i = 0; $i < 200000; $i++) {
    $n += back($i);
}
echo $n, "\n";
echo memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "grew\n";
