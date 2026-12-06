<?php
// strpos / substr_count / str_replace / explode over the unsafe stdlib surface: offsets, needle lengths, edges.
foreach ([["abcabc", "c", 0], ["abcabc", "c", 3], ["abcabc", "ca", -4], ["abcabc", "", 6], ["abcabc", "", -2],
          ["abc", "abcd", 0], ["", "a", 0], ["aaa", "aa", 1], ["a\0b\0c", "\0c", 0], ["xyz", "z", -1]] as [$h, $n, $o]) {
    var_dump(strpos($h, $n, $o));
}
try { strpos("abc", "a", 4); } catch (\ValueError $e) { echo $e->getMessage(), "\n"; }
var_dump(substr_count("hello hello hello", "ll"), substr_count("aaaa", "aa"), substr_count("abcabc", "b", 2), substr_count("abcabc", "b", 1, 3), substr_count("abcabc", "c", -3));
foreach ([["O", "0", "FOO BOO"], ["ab", "xyz", "abcabcab"], ["a", "", "banana"], ["na", "NANA", "banana"], ["zz", "y", "banana"],
          ["banana", "x", "banana"], ["long-needle", "x", "short"], ["", "x", "abc"], ["\0", "-", "a\0b\0"]] as [$s, $r, $subj]) {
    $out = str_replace($s, $r, $subj, $c);
    var_dump($out, $c);
}
var_dump(str_replace(["a", "b"], ["b", "c"], "ab", $c2), $c2, str_replace("a", "b", ["x" => "aa", "y" => "ba"], $c3), $c3);
$f = 'str_replace';
var_dump($f("l", "L", "hello"));
foreach ([[",", "a,b,,c"], [",", ""], [",", ","], ["::", "a::b::c"], ["ab", "abab"], ["x", "no-separator"]] as [$d, $s]) {
    var_dump(explode($d, $s));
}
var_dump(explode(",", "a,b,c,d", 2), explode(",", "a,b,c,d", -2), explode(",", "a,b,c,d", 0), explode(",", "a", -1));
$big = str_repeat("word,", 1000);
var_dump(count(explode(",", $big)), strlen(str_replace("word", "w", $big)), substr_count($big, "rd,w"));
