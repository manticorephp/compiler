<?php
function memo(int $i): mixed {
    static $cache = null;
    static $n = 0;
    if ($cache === null) { $cache = "first"; }
    $n++;
    if ($i === 2) { $cache = [1, 2]; }
    if ($i === 3) { $cache = 1.5; }
    return $cache;
}
function show(mixed $v): string { return is_array($v) ? "arr" : (string)$v; }
for ($i = 1; $i <= 4; $i++) { echo show(memo($i)), " "; }
echo "\n";
