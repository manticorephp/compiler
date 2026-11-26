<?php
// more values live across calls than callee-saved registers: the rest ride caller-saved registers saved around each call
function noise(int $x): int { return ($x * 7) % 13; }
function fnoise(float $x): float { return $x * 0.5; }
function many(int $n): void
{
    $a = $n + 1; $b = $n + 2; $c = $n + 3; $d = $n + 4; $e = $n + 5; $f = $n + 6; $g = $n + 7;
    $h = $n + 8; $i = $n + 9; $j = $n + 10; $k = $n + 11; $l = $n + 12; $m = $n + 13; $o = $n + 14;
    $fa = $n * 1.5; $fb = $n * 2.5; $fc = $n * 3.5; $fd = $n * 4.5; $fe = $n * 5.5; $ff = $n * 6.5;
    $fg = $n * 7.5; $fh = $n * 8.5; $fi = $n * 9.5; $fj = $n * 10.5;
    $acc = 0;
    $facc = 0.0;
    for ($t = 0; $t < 50; $t++) {
        $acc += noise($t + $a) + noise($b) + $c;
        $facc += fnoise($fa + $t);
        if ($t % 17 === 0) {
            $acc += noise($d) + noise($e);
        }
    }
    echo $a + $b + $c + $d + $e + $f + $g + $h + $i + $j + $k + $l + $m + $o, "\n";
    echo $fa + $fb + $fc + $fd + $fe + $ff + $fg + $fh + $fi + $fj, "\n";
    echo $acc, " ", $facc, "\n";
}
many(3);
many(-40);
