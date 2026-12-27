<?php
// full-width ISO strings are read without the recognizers; their near misses still go through them
date_default_timezone_set('UTC');
foreach (['2026-03-04 05:06:07', '2026-03-04T05:06:07', '2026-03-04t23:59:59', '2026-03-04', ' 2026-03-04 05:06:07 ',
     '2026-02-30', '2026-03-04 24:00:00',
    '2026-03-04 05-06-07', '2026-3-4 5:06:07', '2026-03-04 05:06', '20260304', '2026/03/04', 'abcd-ef-gh'] as $v) {
    try {
        $d = new DateTimeImmutable($v);
        echo var_export($v, true), ' ', $d->format('Y-m-d H:i:s P'), ' ', var_export(strtotime($v), true), "\n";
    } catch (Exception $e) {
        echo var_export($v, true), ' fail ', var_export(strtotime($v), true), "\n";
    }
}
