<?php
// @nbe-rounds
// strcmp / strncmp / strcasecmp / strncasecmp: typed and erased arguments, limits, high bytes, NULs, sorts.
function sg(int $x): int { return $x <=> 0; }
$cases = ['', 'a', 'abc', 'abd', 'ab', 'ABC', 'aBc', "a\0b", "a\0c", "a\0", "\xff", "\x01", "\x80z", "Z", "z", '@', '[', '`', '{', 'hello world', 'hello World'];
function erase(mixed $v): mixed { return $v; }
foreach ($cases as $x) {
    foreach ($cases as $y) {
        $r = [strcmp($x, $y), strcasecmp($x, $y)];
        foreach ([0, 1, 2, 3, 100] as $l) {
            $r[] = strncmp($x, $y, $l);
            $r[] = strncasecmp($x, $y, $l);
        }
        $ex = erase($x);
        $ey = erase($y);
        if ($r !== [strcmp($ex, $ey), strcasecmp($ex, $ey), strncmp($ex, $ey, 0), strncasecmp($ex, $ey, 0), strncmp($ex, $ey, 1), strncasecmp($ex, $ey, 1),
            strncmp($ex, $ey, 2), strncasecmp($ex, $ey, 2), strncmp($ex, $ey, 3), strncasecmp($ex, $ey, 3), strncmp($ex, $ey, 100), strncasecmp($ex, $ey, 100)]) {
            echo "erased mismatch\n";
        }
        echo bin2hex($x), ' ', bin2hex($y), ' ', implode(',', $r), "\n";
    }
}
$w = ['pear', 'Apple', 'apple', 'fig', '', 'Fig', "z\xff", 'zz', 'a'];
sort($w, SORT_STRING); echo implode('|', array_map('bin2hex', $w)), "\n";
sort($w, SORT_STRING | SORT_FLAG_CASE); echo implode('|', array_map('bin2hex', $w)), "\n";
$k = array_flip($w); ksort($k, SORT_STRING); echo implode('|', array_map('bin2hex', array_keys($k))), "\n";
usort($w, 'strcmp'); echo implode('|', array_map('bin2hex', $w)), "\n";
usort($w, 'strcasecmp'); echo implode('|', array_map('bin2hex', $w)), "\n";
usort($w, fn($a, $b) => $b <=> $a); echo implode('|', array_map('bin2hex', $w)), "\n";
try { strncmp('a', 'b', -1); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
try { strncasecmp('a', 'b', -1); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
