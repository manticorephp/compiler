<?php
class CS { public array $act = []; }
final class CCS extends CS {
    /** @var float[] */
    public array $pe = [];
}
final class R {
    /** @param CCS $m */
    public static function sel(CS $m): int {
        $m->pe[3] = 1.5;
        unset($m->pe[9]);
        $n = 0;
        foreach ($m->pe as $id => $e) { $n += $id; }
        return $n + count($m->pe);
    }
}
echo R::sel(new CCS), "\n";
