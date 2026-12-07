<?php
function opt(string $k, array $d) { return ['x' => 1] ; }
function f(bool $a, bool $b, array $objs) {
    if ($a) {
        if ($b) {
            $params[] = opt('p', []);
            foreach ($objs as $o) { $params[] = $o; }
            $params = array_merge([], ...$params);
            var_dump($params);
        }
    }
}
f(true, true, [['y' => 2], ['z' => 3]]);
f(true, false, []);
