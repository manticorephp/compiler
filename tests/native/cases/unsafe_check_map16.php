<?php
// @nbe-check
$table = '';
for ($i = 0; $i < 256; $i++) { $table .= chr($i ^ 32); }
$s = 'abcdefghijklmnopqrstuvwxyz';
$out = \Runtime\Unsafe\str_alloc(32);
$o = \Runtime\Unsafe\addr($out);
$p = \Runtime\Unsafe\addr($s);
$t = \Runtime\Unsafe\addr($table);
\Runtime\Unsafe\map16($o, $p, 0, 10, $t);
\Runtime\Unsafe\reverse16($o, $p, 16, 0);
echo $out, "\n";
\Runtime\Unsafe\lookup16($o, $o, 17, 0, $t);
