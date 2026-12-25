<?php
// The native lowering of flip16 (and flip_case over it) against its definition, over every byte value.
use function Runtime\Unsafe\{addr, str_alloc, flip16, flip_case};

function want(string $s, int $lo, int $hi): string
{
    $o = '';
    for ($i = 0; $i < strlen($s); $i++) {
        $b = ord($s[$i]);
        $o .= chr($b >= $lo && $b <= $hi ? $b ^ 32 : $b);
    }
    return $o;
}

$all = '';
for ($i = 0; $i < 256; $i++) {
    $all .= chr($i);
}
$bad = 0;
foreach ([[97, 122], [65, 90], [0, 255], [0, 0], [255, 255], [128, 200], [100, 99], [127, 128]] as [$lo, $hi]) {
    $out = str_alloc(256);
    for ($i = 0; $i < 256; $i = $i + 16) {
        flip16(addr($out), addr($all), $i, $lo | 512, $hi);
    }
    $bad += $out === want($all, $lo, $hi) ? 0 : 1;
    for ($n = 0; $n <= 49; $n++) {
        $s = substr($all, 90 + $lo % 7, $n);
        $out = str_alloc($n);
        flip_case(addr($out), addr($s), $n, $lo, $hi);
        $bad += $out === want($s, $lo, $hi) ? 0 : 1;
    }
}
echo $bad, "\n";
