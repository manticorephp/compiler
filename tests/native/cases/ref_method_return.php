<?php
class Reg {
    public array $items = [1, 2];
    private static int $count = 0;
    public function &counter(): int { static $c = 0; return $c; }
    public static function &cnt(): int { return self::$count; }
    public function &fresh(int $i): string { $s = "f" . $i; return $s; }
    public static function &sfresh(int $i): array { $a = [$i]; return $a; }
}
abstract class Src { abstract public function &val(): int; }
class Src1 extends Src { public function &val(): int { static $v = 1; return $v; } }
class Src2 extends Src { public function &val(): int { static $v = 100; return $v; } }
function pick(int $i): Src { return $i % 2 ? new Src1() : new Src2(); }
$g = new Reg();
$r = &$g->counter();
$r += 10;
echo $g->counter(), "\n";
$r++;
echo $g->counter() + 1, "\n";
$f = &$g->fresh(3);
$f .= "x";
echo $f, " ", $g->fresh(4), "\n";
$sa = &Reg::sfresh(7);
$sa[] = 8;
echo implode(",", $sa), " ", count(Reg::sfresh(1)), "\n";
for ($i = 0; $i < 4; $i++) {
    $v = &pick($i)->val();
    $v += $i;
}
echo pick(1)->val(), " ", pick(0)->val(), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $f = &$g->fresh($i);
    $f .= "y";
    $sa = &Reg::sfresh($i);
    $sa[] = "z";
    $w = $g->fresh($i) . "!";
}
echo $f, " ", count($sa), " ", $w, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
