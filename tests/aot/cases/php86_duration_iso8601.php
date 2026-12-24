<?php
// PHP 8.6 Time\Duration::fromIso8601DurationString
use Time\Duration as D;

foreach ([
    'PT0S', 'PT1S', 'PT1H', 'PT1M', 'PT1H2M3S', 'PT90M', 'PT25H', 'P0D', 'PT0H0M0S', 'PT01S', 'P0Y0M0W0DT1S',
    "\tPT1S\n", ',PT1S,,', 'P0000-00-00T04:05:06', 'P0001-02-03T04:05:06', 'P1D', 'P1W', 'P1Y', 'P1M', 'P1DT1H', 'P1W1D',
    'PT', 'P', '', 'P0DT', 'pt1s', 'PT1s', 'PT-1S', '-PT1S', 'PT 1S', 'PT1.5S', 'PT1,5S', 'PT3S2M', 'PT1M1M', 'P1D1W', 'PT1',
    'PT1S x', "PT1S\0", 'PT000000000001S', 'PT0000000000001S', 'PT9223372035S', 'PT9223372036S', 'PT99999999999999999999S',
    'PT2562047H', 'PT2562048H', 'P0000-13-00T00:00:00', 'P0000-00-00T99:99:99',
] as $s) {
    echo json_encode($s), ': ';
    try {
        $d = D::fromIso8601DurationString($s);
        echo $d->seconds, ',', $d->nanoseconds, "\n";
    } catch (\Time\TimeException $e) {
        echo $e->getMessage(), "\n";
    }
}
