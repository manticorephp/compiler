<?php
class CS { public array $h = []; public array $o = []; }
class CS2 extends CS { public $extra = 1; }
function run(array $running): void {
    foreach ($running as $i => [$multi, &$responses]) {
        foreach ($responses as $j => $r) {
            while ($multi->h[$j] ?? false) {
                $chunk = array_shift($multi->h[$j]);
                echo "$i/$j: ", var_export($chunk, true), "\n";
            }
        }
    }
}
$a = new CS(); $a->h = [1 => ['x', 'y'], 2 => ['z']];
$b = new CS2(); $b->h = [5 => ['p']];
$ra = [1 => 'r1', 2 => 'r2'];
$rb = [5 => 'r5'];
run([[$a, &$ra], [$b, &$rb]]);
var_dump($a->h, $b->h);
