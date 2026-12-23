<?php
// @nbe-check
$s = 'abc';
$p = \Runtime\Unsafe\addr($s);
echo \Runtime\Unsafe\find_byte($p, 3, 99), "\n";
echo \Runtime\Unsafe\find_byte($p, 64, 122), "\n";
