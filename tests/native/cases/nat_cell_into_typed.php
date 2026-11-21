<?php
// @nbe-openssl
// a cell stored into an int local / typed array slot / an int-typed `=== null`, a cell local's array write-back
function posAfter(string $hay): int {
    $bar = strpos($hay, '|');
    if ($bar === false) { return -1; }
    $pos = $bar + 1;
    return $pos;
}
echo posAfter("ab|c"), " ", posAfter("abc"), "\n";
class P { public array $l = []; public function __construct() { $this->l[] = 'p'; } }
$p = (new ReflectionClass('P'))->newInstance();
$rp = new ReflectionProperty('P', 'l');
$rp->setValue($p, ['x', 'y']);
var_dump($p->l);
try { $rp->setValue($p, 5); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
function f(int $a, int $b): array {
    if ($a < 10) {
        $q = intdiv($a, $b);
        return [(string)$q, (string)($a - $q * $b)];
    }
    $q = [0, 0, 0];
    $q[1] = 5;
    return [(string)count($q), (string)$q[1]];
}
echo implode(",", f(7, 2)), " ", implode(",", f(20, 3)), "\n";
interface H { public function gc(int $m): int; }
class Hd implements H { public function gc(int $m): int { return $m * 2; } }
function gcv(?H $h, mixed $cb, int $max): int {
    if ($cb !== null) {
        $r = $cb($max);
        return ($r === false || $r === null) ? 0 : (int)$r;
    }
    if ($h !== null) {
        $r = $h->gc($max);
        return ($r === false || $r === null) ? 0 : (int)$r;
    }
    return -1;
}
echo gcv(new Hd(), null, 4), " ", gcv(null, fn($m) => false, 4), " ", gcv(null, fn($m) => "7", 4), "\n";
