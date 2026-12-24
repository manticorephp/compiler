<?php
// A bare `array` static property typed from its literal default keeps that element type when a whole store changes it.
// issue: #996
class S { public static array $s = ['a']; }
S::$s = [5];
echo S::$s[0] + 1, "\n";
