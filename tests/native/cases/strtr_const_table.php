<?php
// strtr with two literal strings: the byte map is built at compile time (one table, no per-call compare).
class H {
    const U = '_ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    const L = '-abcdefghijklmnopqrstuvwxyz';
    static function norm(string $k): string { return strtr($k, self::U, self::L); }
}
function lower(string $s): string { return strtr($s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'); }
function upper(string $s): string { return strtr($s, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'); }
function dup(string $s): string { return strtr($s, 'aab', 'xyz'); }          // last duplicate wins: a -> y
function shorter(string $s): string { return strtr($s, 'abc', 'x'); }        // the shorter bounds the map
function longer(string $s): string { return strtr($s, 'a', 'xyz'); }
function empty_from(string $s): string { return strtr($s, '', 'abc'); }
function bin(string $s): string { return strtr($s, "\x00\xff\n", "\x01\x80 "); }
function rot(string $s): string { return strtr($s, 'abcdefghijklmnopqrstuvwxyz', 'nopqrstuvwxyzabcdefghijklm'); }
foreach (['Content_Type', 'X-FORWARDED-for', 'already-lower', '', 'MiXeD_cAsE', 'zzz AAA'] as $k) {
    echo H::norm($k), '|', lower($k), '|', upper($k), '|', dup($k), '|', shorter($k), '|', longer($k), '|', empty_from($k), '|', rot($k), "\n";
}
echo bin("a\x00b\xff\nc") === "a\x01b\x80 c" ? "bin ok" : "bin bad", "\n";
$s = 'HELLO';
$t = strtr($s, 'HL', 'jr');
echo $s, ' ', $t, "\n";
