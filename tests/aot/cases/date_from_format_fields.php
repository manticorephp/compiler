<?php
date_default_timezone_set('UTC');
$cases = [
    ['Y-m-d H:i:s', '2026-12-20 18:34:20'], ['Y-n-j G:i:s', '2026-1-2 3:4:5'], ['d/m/y', '07/08/26'],
    ['U', '1797788060'], ['U', '-86400'], ['U.u', '1797788060.5'], ['U.u', '1797788060.123456'],
    ['Y-m-d H:i:s.v', '2026-01-02 03:04:05.12'], ['Y-m-d|', '2026-03-04'], ['!d M Y', '5 Mar 2026'],
    ['D, d F Y g:i A', 'Fri, 04 March 2026 11:05 PM'], ['Y-m-d\TH:i:sP', '2026-03-04T05:06:07+02:30'], ['Y-m-d O', '2026-03-04 Z'],
    ['??-Y', 'ab-2026'], ['*-Y', 'abc-2026'],
    ['Y', '26'], ['Y', '20a6'], ['y', '2'], ['d', ''], ['d', 'x1'], ['H:i', '123:00'], ['U', '-'], ['U', 'x'], ['Y-m-d', '2026-03'], ['u', '1234567'],
];
foreach ($cases as [$f, $v]) {
    $d = DateTime::createFromFormat($f, $v);
    // a format with no day takes it from today: print only the year
    $dated = strpbrk($f, 'djU') !== false;
    echo "$f <$v> ", $d === false ? 'false' : $d->format(!$dated ? 'Y P' : ($f[0] === '!' || str_contains($f, '|') || str_contains($f, 'H') || $f[0] === 'U' ? 'Y-m-d H:i:s.u P' : 'Y-m-d P')), "\n";
}
