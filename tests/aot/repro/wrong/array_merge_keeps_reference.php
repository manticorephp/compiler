<?php
// array_merge copies a referenced element by value; php keeps it shared with the reference
// issue: #1121
$w = ['r' => 'ref'];
$v = &$w['r'];
$c = array_merge($w, ['n' => 1]);
$v = 'after';
echo $c['r'], "\n";
