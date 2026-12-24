<?php
// A closure outside the class can call a private constructor
// issue: #1089
class C { private function __construct() {} }
$f = fn() => new C();
try { $f(); echo "made\n"; } catch (\Error $e) { echo $e->getMessage(), "\n"; }
