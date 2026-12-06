<?php
// strspn / strcspn over masks with NUL, high bytes, one byte (memchr), empty; offsets and lengths of every sign
$t = ["hello world", "", "abc\0def", "\xff\xfe\x80abc", "aaaaabbbb"];
$m = ["lo", "", "a", "\0", "\xff\x80", "abcdefghijklmnopqrstuvwxyz", "\x7f\x80\xc0\xff"];
foreach ($t as $s) foreach ($m as $k) foreach ([0, 1, -3, 20] as $o) foreach ([null, 2, -1, 0] as $l) {
  echo strspn($s, $k, $o, $l), ",", strcspn($s, $k, $o, $l), " ";
}
echo "\n";
