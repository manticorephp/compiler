<?php
// php on macOS classifies bytes >= 0x80 as letters under its default C.UTF-8 LC_CTYPE; Linux does not
setlocale(LC_CTYPE, "C");
function inputs(): array
{
    $base = "aZ09 .\\+*?[^]\$()'\"\0\x80\xff\r\n\t&<>=%/-_~;#";
    $out = ['', str_repeat("'", 6000), str_repeat("\xff", 6000), str_repeat('a', 6000), str_repeat(' ', 6000)];
    foreach ([1, 2, 3, 7, 8, 9, 15, 16, 17, 63, 64, 65, 76, 77, 152, 6000] as $n) {
        $out[] = substr(str_repeat($base, intdiv($n, strlen($base)) + 1), 0, $n);
        $out[] = substr(str_repeat('abcdefgh', intdiv($n, 8) + 1), 0, $n);
    }
    foreach (['-', "'", '--', "''", '-a-', "'a'", 'a - b \'x -y z-', "  -x- 'y' don't e-mail ", 'a1b2c3', '..a..', 'x-', "x'", '-- --', 'Ab cD', 'z.a..b'] as $s) {
        $out[] = $s;
    }
    return $out;
}
function p(string $r): void
{
    echo strlen($r), ':', md5($r), "\n";
    $k = [$r => 1];
    if (!isset($k[$r]) || ($r === '') !== (strlen($r) === 0)) { echo "bad string\n"; }
}
$prev = 'kitten';
foreach (inputs() as $s) {
    $copy = md5($s);
    p(str_repeat($s, 0));
    p(str_repeat($s, 1));
    p(str_repeat($s, 3));
    $n = strlen($s);
    foreach ([0, $n, $n + 1, $n + 2, $n + 7, $n + 40] as $len) {
        foreach ([' ', '-', 'ab', '123456789'] as $pad) {
            p(str_pad($s, $len, $pad, STR_PAD_RIGHT));
            p(str_pad($s, $len, $pad, STR_PAD_LEFT));
            p(str_pad($s, $len, $pad, STR_PAD_BOTH));
        }
    }
    p(chunk_split($s));
    p(chunk_split($s, 1, ''));
    p(chunk_split($s, 3, '-'));
    p(chunk_split($s, 8, "<br>\n"));
    p(chunk_split($s, max(1, $n), '|'));
    p(chunk_split($s, $n + 1, '|'));
    foreach ([null, '', '0..9', "'-", 'a..z._', "\x80..\xff", 'z..a', '..', '3'] as $chars) {
        var_export(str_word_count($s, 0, $chars));
        echo "\n", md5(var_export(str_word_count($s, 1, $chars), true)), ' ', md5(var_export(str_word_count($s, 2, $chars), true)), "\n";
    }
    echo md5(var_export(count_chars($s), true)), ' ', md5(var_export(count_chars($s, 0), true)), ' ',
        md5(var_export(count_chars($s, 1), true)), ' ', md5(var_export(count_chars($s, 2), true)), "\n";
    p(count_chars($s, 3));
    p(count_chars($s, 4));
    $t = substr($prev, 0, 40);
    echo levenshtein($s, $t), ' ', levenshtein($t, $s), ' ', levenshtein($s, $t, 2, 3, 5), ' ', levenshtein($s, $t, 5, 3, 2),
        ' ', levenshtein($s, $t, 1, 10, 1), ' ', levenshtein($s, $s === '' ? '' : substr($s, 1, 40)), "\n";
    $prev = $s;
    if (md5($s) !== $copy) { echo "mutated\n"; }
}
foreach ([
    fn() => str_pad('a', 5, ''),
    fn() => str_pad('a', 5, ' ', 3),
    fn() => str_pad('abc', 2, ''),
    fn() => str_repeat('a', -1),
    fn() => chunk_split('a', 0),
    fn() => chunk_split('', -1),
    fn() => chunk_split(''),
    fn() => str_word_count('a', 3),
    fn() => str_word_count('', -1),
    fn() => str_word_count('', 1),
    fn() => str_word_count('', 0),
    fn() => count_chars('a', 5),
    fn() => count_chars('', -1),
    fn() => levenshtein('', 'abc', 7, 1, 1),
    fn() => levenshtein('abc', '', 1, 1, 7),
] as $f) {
    try {
        var_export($f());
        echo "\n";
    } catch (ValueError $e) {
        echo $e->getMessage(), "\n";
    }
}
