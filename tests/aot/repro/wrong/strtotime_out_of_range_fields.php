<?php
// strtotime accepts month 13 or minute 61 and misreads a junk separator, where php answers false or another instant
// issue: #1122
date_default_timezone_set('UTC');
foreach (['2026-13-04 05:06:07', '2026-03-04 05:61:07', '2026-03-04 05:06:61', '2026-03-04x05:06:07', '2026-03-0a'] as $v) {
    $t = strtotime($v);
    echo $v, ' ', $t === false ? 'false' : gmdate('Y-m-d H:i:s', $t), "\n";
}
