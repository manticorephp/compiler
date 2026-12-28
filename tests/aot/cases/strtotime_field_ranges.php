<?php
// each date and time layout takes only the field values php's grammar has, and a single letter is a military zone
date_default_timezone_set('UTC');
$base = gmmktime(12, 0, 0, 3, 4, 2026);
$inputs = [
    // the last value of each field, and one past it
    '2026-12-31', '2026-12-32', '2026-13-01', '2026-00-00', '2026-02-31',
    '2026/12/31', '2026/12/32', '2026/13/01',
    '12/31/2026', '12/32/2026', '13/01/2026',
    '31.12.2026', '32.12.2026', '01.13.2026',
    '31-12-2026', '32-12-2026', '01-13-2026',
    '20261231', '20261232', '20261301',
    '31 July 2026', '32 July 2026', 'July 31, 2026', 'July 32, 2026',
    '2026-03-04 24:00:00', '2026-03-04 25:00:00', '2026-03-04T05:06:60', '2026-03-04T05:06:61',
    '05:59', '05:60', '24:00', '25:00',
    '12am', '12pm', '13pm', '0am', '12:59pm', '13:00pm', '0:30am',
    // military zones: a to m without j run east, n to y west, z is UTC
    '2026-03-04 05:06:07z', '2026-03-04 05:06:07a', '2026-03-04 05:06:07i', '2026-03-04 05:06:07j',
    '2026-03-04 05:06:07k', '2026-03-04 05:06:07m', '2026-03-04 05:06:07n', '2026-03-04 05:06:07Y',
    '2026-03-04z05:06', '2026-03-04 X 05:06', '2026-03-04 05:06t', '2026/12/09m', '2026-03-04 05:06 est',
    // a day past 31 is not a shorter day and a leftover digit
    '2026-04-33 23:00', '8/33/26', '8/33/26 1953', '8/33/26a',
    // a letter after a month name, an hour or a word is not a zone
    'jan 1a', 'jan 1x', 'jan 20x10:25', 'jan 1 now a', '1 jan 5 am a +1 day', '2026-03-04 a 2026-03-05',
];
foreach ($inputs as $v) {
    $t = strtotime($v, $base);
    echo str_pad($v, 22), $t === false ? 'false' : gmdate('Y-m-d H:i:s', $t), "\n";
}
