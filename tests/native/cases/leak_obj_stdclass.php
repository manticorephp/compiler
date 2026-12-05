<?php
// dynamic properties in a loop: bags, overwritten and unset entries, clones sharing a bag, casts and views are freed.
function round1(int $i): int
{
    $o = new stdClass;
    $o->s = "s" . $i;
    $o->a = [$i, "x" . $i];
    $o->s = "t" . $i;
    $o->o = new stdClass;
    $o->o->k = "k" . $i;
    unset($o->a);
    $c = clone $o;
    $c->s = "c" . $i;
    $q = (object)['n' => "n" . $i, 'm' => $i];
    $v = (array)$q;
    $k = "d" . ($i % 3);
    $q->$k = "v" . $i;
    $q->$k = [$i];
    $n0 = count($q->$k) + strlen($o->{"s"}) + (isset($q->zz) ? 1 : 0) + count((array)($q->zz ?? []));
    $n = 0;
    foreach ($c as $k => $x) {
        $n++;
    }
    return $n0 + strlen($o->s) + strlen($c->s) + count($v) + $n + (isset($o->a) ? 1 : 0);
}

$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += round1($i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += round1($i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
