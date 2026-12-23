<?php
// strlen(base64_decode($s)) on a long string never releases the decoded string: one copy leaks per call
// issue: #1070
$s = str_repeat('abcdefgh', 860);
$n = 0;
$before = 0;
for ($i = 0; $i < 20000; $i++) {
    $n += strlen(base64_decode($s));
    if ($i === 1000) { $before = memory_get_peak_usage(); }
}
$grown = memory_get_peak_usage() - $before;
fwrite(STDERR, "grown $grown\n");
echo $n, ' ', $grown < 8 * 1024 * 1024 ? 'flat' : 'leak', "\n";
