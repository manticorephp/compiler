<?php
// trim / ltrim / rtrim: default mask, one-byte masks (no table), ranges `a..c`, NUL and high bytes, all-trimmed subjects
$subjects = ["  hello  ", "\\\\Foo\\Bar\\", "//a/b//", "", "xxxx", "\0\0ab\0", "\xff\xfeab\xfe", "abcXYZcba", "..a..", "a..b"];
$masks = [" \t\n\r\0\x0B", "\\", "/", "x", "\0", "\xfe\xff", "a..c", "", "."];
foreach ($subjects as $s) {
    foreach ($masks as $m) {
        echo bin2hex(trim($s, $m)), " ", bin2hex(ltrim($s, $m)), " ", bin2hex(rtrim($s, $m)), "\n";
    }
}
echo bin2hex(trim("  x  ")), bin2hex(ltrim("\t\nx")), bin2hex(rtrim("x \0")), "\n";
