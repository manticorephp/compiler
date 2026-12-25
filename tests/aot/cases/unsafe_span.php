<?php
// strspn / strcspn / strpbrk / stripos: masks of 0, 1, 2, 5, 26 and high bytes, NUL, offsets and negative lengths,
// hits at every position across the 16-byte blocks and the overlapping tail.

$masks = ['', 'a', "\0", 'ab', "a\0", 'aeiou', 'abcdefghijklmnopqrstuvwxyz', "\x80\xff", "\x3f\x40\x7f\x80\xbf\xc0"];
$subjects = [
    '', 'a', "\0", 'hello world', "ab\0cd\0\0ef", 'aaaaaaaaaaaaaaaa', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!',
    'The quick brown fox jumps over the lazy dog', "\x3f\x40\x7f\x80\xbf\xc0\xff" . str_repeat("\x80", 30) . 'z',
];
$out = '';
foreach ($subjects as $s) {
    foreach ($masks as $m) {
        foreach ([0, 1, 3, 15, 16, 17, 100, -1, -5, -17, -100] as $off) {
            foreach ([null, 0, 1, 16, 20, -1, -16, -100] as $len) {
                $out .= strspn($s, $m, $off, $len) . ',' . strcspn($s, $m, $off, $len) . ';';
            }
        }
        if ($m === '') {
            try {
                strpbrk($s, $m);
            } catch (\ValueError $e) {
                $out .= $e->getMessage();
            }
        } else {
            $r = strpbrk($s, $m);
            $out .= $r === false ? 'F' : bin2hex($r);
        }
        $out .= "\n";
    }
}
echo md5($out), ' ', strlen($out), "\n";

// every length 0..50 with the one odd byte at every position
$h = '';
for ($n = 0; $n <= 50; $n++) {
    for ($at = 0; $at <= $n; $at++) {
        $s = str_repeat('a', $n);
        $t = str_repeat('.', $n);
        if ($at < $n) {
            $s[$at] = 'Z';
            $t[$at] = "\xfe";
        }
        $p = strpbrk($t, "\xfe\x01");
        $h .= strspn($s, 'ab') . strcspn($s, 'Z9') . strcspn($t, "\xfe\x01") . ($p === false ? 'F' : strlen($p))
            . var_export(stripos($s, 'z'), true) . ';';
    }
}
echo md5($h), ' ', strlen($h), "\n";
var_dump(strspn("aab\0ab", "a"), strcspn("abc\0def", "\0"), strpbrk('This is a test', 'st'), stripos('ABCabc', 'B', -3));

// the callable path
foreach (['strspn', 'strpbrk', 'stripos'] as $f) {
    var_dump($f('the quick brown fox jumps', 'qx'));
}
