<?php
// PHP 8.6 Time\Duration: factories, arithmetic, errors, views
use Time\Duration as D;
use Time\TimeException;

function t(string $l, callable $f) {
    echo "$l: ";
    try {
        $r = $f();
        if ($r instanceof D) { echo $r->seconds, ",", $r->nanoseconds, ",", var_export($r->negative, true), "\n"; }
        else { var_dump($r); }
    } catch (\Throwable $e) {
        echo get_class($e), " ", $e->getMessage(), "\n";
    }
}

$d = D::fromSeconds(3, 5);
var_dump($d);
print_r($d); echo "\n";
var_export($d); echo "\n";
echo json_encode($d), "\n";
var_dump((array) $d, get_object_vars($d));
echo serialize($d), "\n";
print_r(unserialize(serialize($d))); print_r(clone $d); echo "\n";

$max = PHP_INT_MAX;
t('neg s', fn() => D::fromSeconds(-1));
t('neg ns', fn() => D::fromSeconds(1, -1));
t('big ns', fn() => D::fromSeconds(1, 1000000000));
t('edge', fn() => D::fromSeconds(9223372035, 999999999));
t('over', fn() => D::fromSeconds(9223372036));
t('ns edge', fn() => D::fromNanoseconds(9223372035999999999));
t('ns over', fn() => D::fromNanoseconds(9223372036000000000));
foreach ([0, 1, 1500, -1500, $max] as $v) {
    t("ns $v", fn() => D::fromNanoseconds($v));
    t("us $v", fn() => D::fromMicroseconds($v));
    t("ms $v", fn() => D::fromMilliseconds($v));
    t("min $v", fn() => D::fromMinutes($v));
    t("h $v", fn() => D::fromHours($v));
}

$a = D::fromSeconds(3, 5);
$b = D::fromSeconds(1, 999999999);
$n = $a->negate();
$z = D::fromSeconds(0);
t('add', fn() => $a->add($b));
t('sub', fn() => $a->sub($b));
t('sub2', fn() => $b->sub($a));
t('addneg', fn() => $n->add($b));
t('subneg', fn() => $n->sub($b));
t('zneg', fn() => $z->negate());
t('negate', fn() => $n);
t('abs', fn() => $n->absolute());
t('add over', fn() => D::fromSeconds(9223372035, 999999999)->add(D::fromSeconds(0, 1)));
t('sub over', fn() => D::fromSeconds(9223372035)->negate()->sub(D::fromSeconds(1)));
foreach ([0, 1, 2, 3, -1, 1000000, $max] as $k) {
    t("mul $k", fn() => $a->multiplyBy($k));
    t("div $k", fn() => $a->divideBy($k));
    t("ndiv $k", fn() => $n->divideBy($k));
}
t('mul range', fn() => D::fromSeconds(3)->multiplyBy(6148914691236517205));
t('mul int', fn() => D::fromSeconds(3)->multiplyBy(6148914691236517206));
t('mul zero', fn() => $z->multiplyBy($max));

t('w', function () use ($a) { $a->seconds = 1; });
t('dyn', function () use ($a) { $a->zz = 1; });
try { new D(); } catch (\Error $e) { echo $e->getMessage(), "\n"; }
foreach ([['seconds' => 1, 'nanoseconds' => 2, 'negative' => true], ['seconds' => 1, 'nanoseconds' => 2], ['seconds' => '1', 'nanoseconds' => 2, 'negative' => false], ['seconds' => 0, 'nanoseconds' => 0, 'negative' => true]] as $data) {
    t('unserialize', fn() => unserialize('O:13:"Time\\Duration":' . substr(serialize($data), 2)));
}
var_dump(new TimeException('x') instanceof \Exception);
