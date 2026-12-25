<?php
// Unicode 18.0 case tables
foreach ([0x277, 0x27C, 0xAB6B, 0xAB6C, 0x1DF40, 0x1DF48, 0x1DF68, 0x1E030, 0x10D50, 0xA7CB] as $cp) {
    $c = mb_chr($cp);
    echo dechex($cp), ' ', bin2hex(mb_strtoupper($c)), ' ', bin2hex(mb_strtolower($c)), ' ', bin2hex(mb_convert_case($c, MB_CASE_TITLE)), ' ', mb_strwidth($c), "\n";
}
$h = hash_init('md5');
for ($cp = 0; $cp <= 0x1FFFF; $cp++) {
    if ($cp >= 0xD800 && $cp <= 0xDFFF) continue;
    $c = mb_chr($cp);
    hash_update($h, mb_strtoupper($c) . mb_strtolower($c) . mb_convert_case($c, MB_CASE_TITLE) . mb_convert_case($c, MB_CASE_FOLD) . mb_strwidth($c));
}
echo hash_final($h), "\n";
