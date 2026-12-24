<?php
// PHP 8.6: clamp(), SortDirection, ARRAY_FILTER_USE_VALUE, grapheme_strrev().
var_dump(clamp(5, 1, 3), clamp(0, 1, 3), clamp(2, 1, 3), clamp(1.5, 1, 3), clamp(9, 1, 2.5));
var_dump(clamp("c", "a", "b"), clamp(max: 10, value: 20, min: 0));
var_dump(clamp(NAN, 1, 2), clamp(2, 2, 2), clamp(null, 1, 2));
foreach ([[1, 3, 2], [1, NAN, 2], [1, 1, NAN]] as [$v, $lo, $hi]) {
    try { clamp($v, $lo, $hi); } catch (ValueError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
foreach (SortDirection::cases() as $c) { echo $c->name, "\n"; }
var_dump(SortDirection::Ascending instanceof UnitEnum, SortDirection::Ascending instanceof BackedEnum);
var_dump(ARRAY_FILTER_USE_VALUE, array_filter([0, 1, 2], fn($v) => $v > 1, ARRAY_FILTER_USE_VALUE));
foreach (["", "abc", "héllo", "a\r\nb", "e\u{301}x", "👨‍👩‍👧🇺🇦!"] as $s) { var_dump(grapheme_strrev($s)); }
var_dump(bin2hex(grapheme_strrev("ab\xff")));
