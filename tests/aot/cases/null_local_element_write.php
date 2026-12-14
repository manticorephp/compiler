<?php
function g(mixed $x) { return $x; }
function f($ref, array $e) {
    $subject = null;
    if ($ref) {
        if (is_array($ref)) {
            foreach ($ref as $k => $r) {
                $subject[is_string($k) ? $k : (string)$r] = g($r);
            }
        } else {
            $subject = g($ref);
        }
    }
    var_dump($subject);
}
f(['a' => 1, 5 => 'z'], []);
f('s', []);
f(0, []);
function f2(bool $c) { $s = null; if ($c) { $s['a'] = 1; } var_dump($s); }
f2(true); f2(false);
function g2(array $r) { $s = null; foreach ($r as $k => $v) { $s[$k] = $v; } var_dump($s); }
g2([1,2]); g2([]);
