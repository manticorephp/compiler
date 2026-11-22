<?php
/** @return array<int,int> */
function up(): array { return [65 => 97, 66 => 98]; }
/** @return array<int,int> */
function ti(): array { return []; }
/** @return array<int,int> */
function fix(int $m): array {
    static $t = [];
    if (!isset($t[$m])) {
        $t[$m] = $m === 0 ? up() : ti();
    }
    return $t[$m];
}
echo count(fix(0)), count(fix(1)), count(fix(0)), "\n";
/** @return array<int,int> */
function ti2(): array { return []; }
/** @return int[] */
function t2(): array { return []; }
/** @return array<string,int> */
function t3(): array { return []; }
echo count(ti2()), count(t2()), count(t3()), "\n";
$a = t3();
$a['k'] = 5;
foreach ($a as $k => $v) { echo $k, '=', $v, "\n"; }
