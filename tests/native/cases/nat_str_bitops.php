<?php
// byte-wise `& | ^ ~` of strings (prelude __nat_str_bitop): truncation, padding, compound forms
function x(string $a, string $b): string { return $a ^ $b; }
function a(string $a, string $b): string { return $a & $b; }
function o(string $a, string $b): string { return $a | $b; }
function n(string $a): string { return ~$a; }
echo bin2hex(x("abc", "\x01\x02")), " ", bin2hex(a("abc", "\xff\x0f")), "\n";
echo bin2hex(o("ab", "\x01\x02\x03\x04")), " ", bin2hex(o("\x01\x02\x03\x04", "ab")), "\n";
echo bin2hex(n("\x00\xff\x0f")), " [", bin2hex(x("", "abc")), "] ", bin2hex(o("", "abc")), "\n";
$mask = "\x37\xfa\x21\x3d";
$m = "Hello" ^ substr(str_repeat($mask, 2), 0, 5);
echo bin2hex($m), " ", $m ^ substr(str_repeat($mask, 2), 0, 5), "\n";
$s = "abcd";
$s ^= "    ";
echo $s, "\n";
$s |= "\x20\x20";
echo $s, "\n";
$s &= "\xdf\xdf\xdf";
echo $s, "\n";
for ($i = 0; $i < 3; $i++) {
    $t = str_repeat("k", 4) . $i;
    echo strlen($t ^ "\x01\x01\x01\x01\x01"), ' ';
}
echo "\n";
