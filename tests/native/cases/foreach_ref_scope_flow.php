<?php
// by-ref foreach scoping is flow-sensitive: a whole store kills the element references, a switch arm that ends in break/return never reaches code the loop did not run before (the Doctrine escapeFunction shape)

function kill_then_read(mixed $p) {
    $r = $p;
    foreach ($r as &$v) { $v *= 2; }
    $r = implode('-', $r);
    return $r;
}

function kill_then_copy(array $r) {
    foreach ($r as &$v) { $v += 1; }
    $r = [9, 8];
    $c = $r;
    $c[] = 7;
    return json_encode([$r, $c]);
}

function doctrine_shape(mixed $parameter) {
    $result = $parameter;
    switch (true) {
        case is_array($result):
            foreach ($result as &$v) {
                $v = '<' . $v . '>';
            }
            $result = implode(',', $result);
            break;
        case $result instanceof Stringable:
            $result = (string) $result;
            break;
        case $result === null:
            $result = 'null';
            break;
    }
    return $result;
}

function arm_return($x, array $r) {
    switch ($x) {
        case 1:
            foreach ($r as &$v) { $v++; }
            return count($r);
        case 2:
            $c = $r;
            return json_encode($c);
        default:
            return json_encode($r);
    }
}

function store_both_branches(bool $c, array $r) {
    foreach ($r as &$v) { $v *= 10; }
    if ($c) {
        $r = [0];
    } else {
        $r = [1];
    }
    $copy = $r;
    return json_encode([$r, $copy]);
}

function break_in_if_killed(bool $b, array $r) {
    switch (1) {
        case 1:
            foreach ($r as &$v) { $v++; }
            if ($b) {
                $r = [4];
                break;
            }
            $r = [5];
            break;
    }
    $c = $r;
    return json_encode([$r, $c]);
}

function store_before_loop_only(array $r) {
    $r = [1, 2];
    foreach ($r as &$v) { $v += 5; }
    return json_encode($r);
}

class S { public function __toString(): string { return 'S!'; } }

echo kill_then_read([1, 2, 3]), "\n";
echo kill_then_copy([1, 2]), "\n";
echo doctrine_shape([1, 2]), ' ', doctrine_shape(new S), ' ', doctrine_shape(null), ' ', var_export(doctrine_shape(5), true), "\n";
echo arm_return(1, [1, 2]), ' ', arm_return(2, [3]), ' ', arm_return(3, [4]), "\n";
echo store_both_branches(true, [1, 2]), ' ', store_both_branches(false, [1, 2]), "\n";
echo break_in_if_killed(true, [1, 2]), ' ', break_in_if_killed(false, [1, 2]), "\n";
echo store_before_loop_only([0]), "\n";
