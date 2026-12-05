<?php
// names the static stdlib demand must find without a second front-end round (NBE_ROUNDS=1): string literals that
// spell a libc binding's bare name, a class only a catch names, helpers the front end rewrites a call into
echo strlen("x") > 0 ? "read" : "fail", "\n";
echo strlen("x") > 5 ? "still" : "free", "\n";
$fb = new Fiber(function () { return 1; });
try { $fb->resume(); } catch (\FiberError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
echo count([[1, 2], [3]], COUNT_RECURSIVE), "\n";
echo call_user_func('strtoupper', 'q'), "\n";
$c = fn (string $s): string => strrev($s);
echo $c('abc'), "\n";
echo $_SERVER['argc'], "\n";
function gen() { yield 1; yield 2; }
foreach (gen() as $g) { echo $g; }
echo "\n";
