<?php
// A string offset whose key is only known at run time (a mixed value) follows php's key rules on
// read, isset, `??` and empty: an integer string is that int, a non-numeric one is absent.
function key_of(int $i): mixed { return [1, '2', 'x', -1, '0'][$i]; }
$s = 'abc';
for ($i = 0; $i < 5; $i++) {
    $k = key_of($i);
    echo json_encode($k), ': isset=', var_export(isset($s[$k]), true), ' coalesce=', $s[$k] ?? 'd', ' empty=', var_export(empty($s[$k]), true), "\n";
}
echo $s[key_of(0)], $s[key_of(1)], $s[key_of(3)], "\n";
function sb(): string { echo "sb "; return 'abc'; }
function si(): int { echo "si "; return 1; }
var_dump(sb()[si()] ?? 'q');
var_dump(sb()[9] ?? 'q');
