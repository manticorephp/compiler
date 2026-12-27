<?php
// more patterns than the match-block table holds, a pattern nested in its own callback, and createFromFormat separators
$n = 0;
for ($round = 0; $round < 3; $round++) {
    for ($i = 0; $i < 600; $i++) {
        if (preg_match('/^x' . $i . '-(\d+)$/', "x$i-$round", $m) === 1) $n += (int)$m[1] + 1;
    }
}
echo $n, "\n";
echo preg_replace_callback('/\d+/', function (array $m): string {
    preg_match('/\d+/', 'z9', $inner);
    return preg_replace_callback('/\d+/', fn(array $k): string => $k[0] . $k[0], $m[0] . $inner[0]);
}, 'a1 b22'), "\n";
foreach (['2026-03-04 05:06:07', '2026-03-04T05:06:07', '2026/03-04 05:06:07', '2026-03-04 05-06-07'] as $v) {
    $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, new DateTimeZone('UTC'));
    echo $d === false ? 'false' : $d->format('c'), "\n";
}
