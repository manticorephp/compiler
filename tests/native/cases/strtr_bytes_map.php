<?php
// strtr(string, from, to): one-pass byte map; last duplicate wins, shorter of from/to used, binary-safe
const UP = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
const LO = 'abcdefghijklmnopqrstuvwxyz';
function t(string $s, string $f, string $t): void { echo bin2hex(strtr($s, $f, $t)), "\n"; }
t('Content-Type', UP, LO);
t('content-type', UP, LO);
t('', UP, LO);
t('abc', '', 'xyz');
t('abc', 'abc', '');
t('abcabc', 'ab', 'xyz');      // to longer: extra ignored
t('abcabc', 'abc', 'x');       // to shorter: only a -> x
t('aaa', 'aa', 'xy');          // duplicate from: last wins
t('abab', 'abab', 'xyzw');     // a -> z, b -> w
t('a-b_c', '-_', '__');
t('a-b_c', "-_", "_-");
t("a\0b\xff\x80c", "\0\xff\x80", "\x01\xfe\x7f");
t('abc', 'b', "\0");
t('hello', 'l', 'l');
echo md5(strtr(str_repeat("ab", 300), "ab", "ba")), "\n";
$s = 'shared';
$u = strtr($s, 's', 'S');
echo $s, ' ', $u, "\n";
$lit = 'keep';
$same = strtr($lit, 'xyz', 'XYZ');
echo $same, ' ', $lit, "\n";
$f = 'k'; $g = 'K';
echo strtr($lit, $f, $g), "\n";
// the table of the last map is reused: alternate maps and an equal map built at run time
$a = 'ab'; $b = 'ba'; $c = 'a' . 'b';
echo strtr('abba', $a, $b), strtr('abba', 'ab', 'xy'), strtr('abba', $c, $b), strtr('abba', 'ab', 'xy'), strtr('abba', 'abc', 'xy'), "\n";
