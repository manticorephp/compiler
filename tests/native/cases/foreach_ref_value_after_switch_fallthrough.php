<?php
// A by-ref foreach value assigned after the loop does not reach the array (switch fallthrough, break in if).
function a(array $r) {
    switch (1) {
        case 1:
            foreach ($r as &$v) { $v *= 3; }
        case 2:
            $c = $r;
            $v = 77;
    }
    return $r;
}
function b(array $r, bool $f) {
    switch (1) {
        case 1:
            foreach ($r as &$v) { $v += 1; }
            if ($f) { break; }
    }
    $v = 31;
    return $r;
}
echo json_encode(a([1, 2])), "\n";
echo json_encode(b([1, 2], true)), "\n";
function c(array $r) {
    switch (1) {
        case 1:
            foreach ($r as &$v) { $v *= 2; }
        case 2:
            $c = $r;
            if ($c) { $v = 9; }
    }
    return $r;
}
function d(array $r) {
    switch (1) {
        case 1:
            foreach ($r as &$v) { if (count($r) < 4) { $r[] = $v + 10; } $v *= 2; }
            $v = 5;
    }
    return $r;
}
function e(array $r) {
    switch (1) {
        case 1:
            foreach ($r as $k => &$v) { $v *= 2; if ($k === 1) { unset($r[$k]); } }
            $v = 6;
    }
    return $r;
}
echo json_encode(c([])), "\n";
echo json_encode(c([1])), "\n";
echo json_encode(d([1, 2])), "\n";
echo json_encode(e([1, 2, 3])), "\n";
