<?php
// ASCII case mapping: every byte, lengths around the 16-byte blocks, the mbstring paths over ASCII runs.
$all = '';
for ($i = 0; $i < 256; $i++) {
    $all .= chr($i);
}
echo md5(strtoupper($all)), ' ', md5(strtolower($all)), "\n";
for ($n = 0; $n <= 33; $n++) {
    $s = substr(str_repeat("@AZ[`az{\x80\xc1\xff0 Mm", 3), $n % 5, $n);
    echo $n, ' ', bin2hex(strtoupper($s)), ' ', bin2hex(strtolower($s)), "\n";
}
$f = ['strtoupper', 'strtolower'];
foreach ($f as $g) {
    echo $g($all) === ($g === 'strtoupper' ? strtoupper($all) : strtolower($all)) ? 'dyn ok' : 'dyn bad', "\n";
}
$ascii = '';
for ($i = 0; $i < 128; $i++) {
    $ascii .= chr($i);
}
$cyr = 'Швидка Бура ЛИСИЦЯ';
$in = ['', 'a', 'Hello, World', $ascii, $cyr, 'ascii then ' . $cyr, $cyr . ' then a long ascii tail, ABC xyz', "bad \xff utf8 Aa"];
for ($n = 0; $n <= 33; $n++) {
    $in[] = str_repeat('a', $n) . 'ї' . str_repeat('Z', 33 - $n) . 'Σ ß';
}
foreach ($in as $s) {
    echo md5(mb_strtoupper($s)), ' ', md5(mb_strtolower($s)), ' ', md5(mb_convert_case($s, MB_CASE_UPPER)), ' ',
        md5(mb_convert_case($s, MB_CASE_LOWER)), ' ', md5(mb_convert_case($s, MB_CASE_TITLE)), "\n";
}
echo mb_strtoupper('abc Where, ї'), ' ', mb_strtolower('ABC'), ' ', mb_strtoupper('abc', 'ISO-8859-9') === "ABC" ? 1 : bin2hex(mb_strtoupper('abc', 'ISO-8859-9')), "\n";
