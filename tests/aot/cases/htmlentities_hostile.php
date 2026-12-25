<?php
// Invalid UTF-8 and double_encode=false must never let markup through unescaped.
$bad = [
    "\x80", "\xbf", "\xff", "\xc0\xaf", "\xc1\xbf", "\xc3", "\xc3\xc3", "\xc3\xa9", "\xe2", "\xe2\x82",
    "\xe2\x82\xac", "\xe0\x80\xaf", "\xed\xa0\x80", "\xf0\x9f", "\xf0\x9f\x98", "\xf0\x80\x80\xaf",
    "\xf4\x90\x80\x80", "\xf5\x80\x80\x80", "\xf0\x9f\x98\x80",
];
$inputs = [''];
foreach ($bad as $b) {
    foreach (['<', '>', '"', "'", '&', '', '<script>', 'a<'] as $m) {
        $inputs[] = "a" . $b . $m;
        $inputs[] = $b . $m . "z";
    }
}
foreach ($inputs as $s) {
    foreach ([0, 2, 3, 4, 7, 8, 11, 12, 15] as $f) {
        echo bin2hex(htmlentities($s, $f)), ' ', bin2hex(htmlspecialchars($s, $f)), "\n";
    }
    echo bin2hex(htmlentities($s)), ' ', bin2hex(htmlspecialchars($s)), "\n";
}
$refs = [
    '&amp;', '&lt;', '&AElig;', '&nbsp;', '&frac12;', '&there4;', '&apos;', '&#039;', '&#65;', '&#x41;', '&#X41;', '&#0;',
    '&#x10FFFF;', '&#x110000;', '&#1114112;', '&#99999999999999999999;', '&foo;', '&a<b;', '&<b>;', '&;', '&#;', '&#x;',
    '&#65', '&amp', '&#x4g;', '& amp;', '&&amp;', "&am\xff;", '&"\';', "&\xc3;", '&thetasym;', '&abcdefghijklmnop;',
];
foreach ($refs as $r) {
    foreach ([0, 2, 3, 11, 35] as $f) {
        echo htmlentities($r . '<' . $r, $f, 'UTF-8', false), ' ', htmlspecialchars($r, $f, 'UTF-8', false), "\n";
    }
}
$l = htmlentities("<\xfc'>\xc3<", 3, 'ISO-8859-1'); echo strpbrk($l, '<>"\'') === false && strlen($l) > 0 ? 'ok' : 'bad', "\n";
$long = str_repeat("é<\xc3'&amp;&", 500);
echo md5(htmlentities($long, 11)), md5(htmlentities($long, 15, 'UTF-8', false)), md5(htmlentities($long, 3)), "\n";
