<?php
class Stamp extends DateTimeImmutable {
    public function __construct(public bool $micro, ?DateTimeZone $tz = null) { parent::__construct('2024-03-10 12:00:00.250000', $tz); }
}
function copyTo(DateTimeImmutable $now): Stamp {
    $d = new Stamp(true, new DateTimeZone('UTC'));
    $d = $d->setTimestamp($now->getTimestamp());
    return $d->setMicrosecond($now->getMicrosecond());
}
$src = new DateTimeImmutable('2001-02-03 04:05:06.123456', new DateTimeZone('UTC'));
$s = copyTo($src);
echo get_class($s), ' ', $s->format('Y-m-d H:i:s.u'), ' ', $s->getMicrosecond(), "\n";
$m = new DateTime('2020-01-01 00:00:00.5', new DateTimeZone('UTC'));
var_dump($m->getMicrosecond(), $m->setMicrosecond(7) === $m, $m->format('u'));
$i = new DateTimeImmutable('@5');
$j = $i->setMicrosecond(999999);
echo $i->format('s.u'), ' ', $j->format('s.u'), "\n";
foreach ([-1, 1000000] as $bad) {
    try { $m->setMicrosecond($bad); } catch (DateRangeError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
    try { $x = $i->setMicrosecond($bad); } catch (DateRangeError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
