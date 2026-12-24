<?php
// PHP 8.6 Time\Duration: comparison operators use the signed value
use Time\Duration as D;

$a = D::fromSeconds(3, 5);
$b = D::fromSeconds(1, 999999999);
$n = $a->negate();
$m = D::fromNanoseconds(5)->negate();
$z = D::fromSeconds(0);
$same = D::fromSeconds(3, 5);
foreach ([[$a, $b], [$b, $a], [$a, $same], [$n, $b], [$n, $m], [$m, $z], [$n, $a], [$z, $z]] as [$x, $y]) {
    var_dump($x < $y, $x <= $y, $x > $y, $x >= $y, $x == $y, $x != $y, $x === $y, $x <=> $y, D::compare($x, $y));
}
function cmp(mixed $x, mixed $y): void { var_dump($x < $y, $x > $y, $x == $y, $x <=> $y); }
cmp($n, $m);
cmp($a, $same);
$list = [$a, $n, $z, $b, $m];
sort($list);
foreach ($list as $d) { echo $d->negative ? '-' : '+', $d->seconds, '.', $d->nanoseconds, ' '; }
echo "\n";
rsort($list);
foreach ($list as $d) { echo $d->negative ? '-' : '+', $d->seconds, '.', $d->nanoseconds, ' '; }
echo "\n";
echo max($a, $b)->seconds, ' ', min($a, $b, $n)->negative ? 'neg' : 'pos', "\n";
var_dump(in_array(D::fromSeconds(3, 5), $list), $list == [$a, $a]);
