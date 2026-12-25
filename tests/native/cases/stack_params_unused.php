<?php
// Unused parameters passed on the stack must not shift the slots of the later ones (#1102).
function ints(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $u, int $i, int $u2, string $s): void {
    echo "$a$h $i $s\n";
}
function mixed_(float $a, float $b, float $c, float $d, float $e, float $f, float $g, float $h,
    int $i1, int $i2, int $i3, int $i4, int $i5, int $i6, int $i7, int $i8,
    float $uf, int $ui, float $x, int $y, float $uf2, int $z): void {
    printf("%.1f %.1f %d %d %.1f %d %d\n", $a, $h, $i1, $i8, $x, $y, $z);
}
function refs(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int &$u, int &$r, int ...$v): void {
    $r += $a + count($v) + $v[1];
}
class K {
    public int $base = 100;
    public function m(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $u, int $i): int {
        return $this->base + $i;
    }
    public static function s(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $u, int $i): int {
        return $i;
    }
}
function run(int $n): void {
    ints($n, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, "x");
    mixed_(1.5, 2, 3, 4, 5, 6, 7, 8.5, $n, 2, 3, 4, 5, 6, 7, 8, 9.5, 9, 10.5, 11, 12.5, 13);
    $u = 0;
    $r = $n;
    refs($n, 2, 3, 4, 5, 6, 7, 8, $u, $r, 20, 30);
    echo $r, "\n";
    $k = new K;
    echo $k->m($n, 2, 3, 4, 5, 6, 7, 8, 9, 10), " ", K::s($n, 2, 3, 4, 5, 6, 7, 8, 9, 11), "\n";
    $base = $n * 1000;
    $c = function (int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $u, int $i) use ($base): int {
        return $base + $i;
    };
    echo $c($n, 2, 3, 4, 5, 6, 7, 8, 9, 12), "\n";
    echo implode(",", array_map([$k, 'm'], [1], [2], [3], [4], [5], [6], [7], [8], [9], [13])), "\n";
}
run(count($argv));
