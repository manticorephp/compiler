<?php
// method_exists() of a Closure says it has no __construct (php: it does)
// issue: #892
function ask(mixed $x, string $m): string { return method_exists($x, $m) ? 'Y' : 'n'; }
echo ask(function () {}, '__construct'), ask(function () {}, '__invoke'), ask(function () {}, 'bind'), ask(function () {}, 'nope'), "\n";
