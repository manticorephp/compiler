<?php
// @nbe-check
$s = 'abcdefghijklmnopqrstuvwxyz';
$p = \Runtime\Unsafe\addr($s);
echo \Runtime\Unsafe\find16($p, 0, 99), "\n";
echo \Runtime\Unsafe\find16($p, 10, 122), ' ', \Runtime\Unsafe\count16($p, 10, 122), "\n";
echo \Runtime\Unsafe\find16($p, 11, 122), "\n";
