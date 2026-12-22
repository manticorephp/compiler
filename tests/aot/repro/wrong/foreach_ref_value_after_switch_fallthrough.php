<?php
// A by-ref foreach value assigned after the loop does not reach the array (switch fallthrough, break in if).
// issue: #906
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
