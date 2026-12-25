<?php
// @nbe-check
$table = str_repeat('0123456789abcdef', 8);
$s = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x3f\x40";
$out = \Runtime\Unsafe\str_alloc(16);
$o = \Runtime\Unsafe\addr($out);
$p = \Runtime\Unsafe\addr($s);
$t = \Runtime\Unsafe\addr($table);
\Runtime\Unsafe\lookup16($o, $p, 0, 0, $t);
echo $out, "\n";
\Runtime\Unsafe\lookup16($o, $p, 0, 1, $t);
echo "past\n";
