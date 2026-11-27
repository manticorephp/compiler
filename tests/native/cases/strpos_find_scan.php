<?php
// strpos / str_contains / substr_count / str_replace over multi-byte needles: first-byte scan, in-place compare,
// periodic haystacks past the false-start bound, needles at the very end, overlapping prefixes
$hays = [
    "GET /index.html HTTP/1.1\r\nHost: example.com\r\nAccept: */*\r\n\r\n",
    str_repeat('a', 100) . 'b',
    str_repeat('ab', 60) . 'abc',
    str_repeat('aab', 30) . 'aaab' . str_repeat('x', 17),
    'xyz',
    '',
    str_repeat("\0\1", 40) . "\0\1\2",
];
$needles = ["\r\n", ': ', "\r\n\r\n", 'aaab', 'ab', 'abc', 'aab', 'b', 'xyz', 'xyzw', "\0\1\2", 'zz', 'HTTP/1.1', str_repeat('a', 50) . 'b'];
$acc = [];
foreach ($hays as $h) {
    foreach ($needles as $n) {
        $p = strpos($h, $n);
        $acc[] = $p === false ? '-' : (string)$p;
        $acc[] = (string)substr_count($h, $n);
        $acc[] = str_contains($h, $n) ? 'y' : 'n';
        $q = strlen($h) >= 3 ? strpos($h, $n, 3) : false;
        $acc[] = $q === false ? '-' : (string)$q;
    }
}
echo implode(',', $acc), "\n";
echo strlen(str_replace('ab', '<>', $hays[2])), ' ', md5(str_replace("\r\n", "|", $hays[0])), "\n";
