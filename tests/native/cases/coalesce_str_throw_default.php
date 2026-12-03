<?php
function f(array $a, ?string $key = null) {
    foreach ($a as $t) {
        if ($t === 'arr') {
            return $key ?? throw new \InvalidArgumentException('need key');
        }
    }
    return 'none';
}
echo f(['arr'], 'k'), f([]), "\n";
try { f(['arr']); } catch (\InvalidArgumentException $e) { echo $e->getMessage(), "\n"; }
function g(?string $k = null, int $i = 3) { return [$k ?? throw new \LogicException('x') => $i]; }
echo json_encode(g('a')), "\n";
