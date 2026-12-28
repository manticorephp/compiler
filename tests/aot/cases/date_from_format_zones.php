<?php
// createFromFormat in UTC and in a zone with DST, offsets, and formats that leave fields to the clock
date_default_timezone_set('Europe/Kyiv');
foreach (['UTC', 'Europe/Kyiv', 'America/New_York', '+03:00'] as $z) {
    foreach (['2026-03-29 03:30:00', '2026-10-25 03:30:00', '1999-12-31 23:59:59'] as $v) {
        $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, new DateTimeZone($z));
        echo $z, ' ', $d->format('c e'), ' ', $d->getTimestamp(), "\n";
    }
}
echo DateTime::createFromFormat('Y-m-d H:i:s', '2026-01-02 03:04:05')->format('c e'), "\n";
echo DateTime::createFromFormat('y-n-j G:i P', '26-1-2 3:04 +05:30')->format('Y-m-d H:i P'), "\n";
$now = DateTime::createFromFormat('H:i', '10:20');
echo $now->format('Y-m-d') === date('Y-m-d') ? 'today' : $now->format('Y-m-d'), ' ', $now->format('H:i'), "\n";
