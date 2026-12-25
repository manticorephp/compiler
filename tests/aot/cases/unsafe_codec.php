<?php
function inputs(): array
{
    $base = "aZ09 .\\+*?[^]\$()'\"\0\x80\xff\r\n\t&<>=%/-_~;#";
    $out = ['', str_repeat("'", 6000), str_repeat("\xff", 6000), str_repeat('a', 6000), str_repeat(' ', 6000)];
    foreach ([1, 2, 3, 7, 8, 9, 15, 16, 17, 44, 45, 46, 63, 64, 65, 90, 6000] as $n) {
        $out[] = substr(str_repeat($base, intdiv($n, strlen($base)) + 1), 0, $n);
        $out[] = substr(str_repeat('abcdefgh', intdiv($n, 8) + 1), 0, $n);
    }
    // hostile base64 and hex, word cases
    foreach (['=', '==', '===', '====', 'A', 'AB', 'ABC', 'ABCD', 'QQ', 'QQ=', 'QQ==', 'QQ===', 'Q===', 'QUI=', 'QUI==',
        'QQ==QQ==', 'QQ== QQ', "Q Q\n=\t=\r", 'QUJD=', 'QUJD====', 'QUJD!', '!QUJD', 'QU=JD', 'QUJDQUJD=', "QUJD\0", "QUJD\x0b",
        "\x80QUJD", '0', '0f', '0F1', '0g', 'g0', '00ff7F80', "0f\0", ' 0f', '0f ', "  hello\tworld-foo_bar\r\nbaz\x0bqux\x0cz ",
        'aaa aaa', 'abcabc', 'zyx...zyx', '..a..', 'abcdefghij0123456789'] as $s) {
        $out[] = $s;
    }
    return $out;
}
function p(string|false $r): void { echo $r === false ? 'false' : strlen($r) . ':' . md5($r), "\n"; }
function check(string|false $r): void
{
    p($r);
    if ($r === false) { return; }
    $k = [$r => 1];
    if (!isset($k[$r]) || ($r === '') !== (strlen($r) === 0)) { echo "bad string\n"; }
}
// php warns and answers false where manticore throws ValueError
function hex(string $s): void
{
    try {
        $r = @hex2bin($s);
        if ($r === false) { throw new ValueError(error_get_last()['message']); }
        check($r);
    } catch (ValueError $e) {
        echo $e->getMessage(), "\n";
    }
}
$many = ['a' => '1', 'b' => '22', 'c' => '', 'd' => 'dddd', 'e' => 'E', 'f' => 'F', 'g' => 'G', 'h' => 'H', 'ab' => '<ab>', 'abc' => '', "'" => '&#039;', '12' => 'x'];
foreach (inputs() as $s) {
    $copy = md5($s);
    check(base64_decode($s));
    check(base64_decode($s, true));
    check(base64_decode(base64_encode($s)));
    check(base64_decode(base64_encode($s), true));
    check(base64_decode(chunk_split(base64_encode($s), 5), true));
    check(bin2hex($s));
    hex($s);
    hex(bin2hex($s));
    hex(strtoupper(bin2hex($s)));
    hex(bin2hex($s) . '0');
    hex(bin2hex($s) . 'x0');
    check(str_rot13($s));
    check(str_rot13(str_rot13($s)));
    check(strtr($s, 'abc', 'xyz'));
    check(strtr($s, 'abc', 'x'));
    check(strtr($s, 'aa', 'xy'));
    check(strtr($s, '', 'xyz'));
    check(strtr($s, "\0\xff'", "123"));
    check(strtr($s, '#', '!'));
    check(strtr($s, ['a' => 'bb', 'ab' => '']));
    check(strtr($s, ['quick' => 'slow', "'" => '', "\xff" => 'ff', '9' => 'nine']));
    check(strtr($s, $many));
    check(strtr($s, ['qqqq' => 'z']));
    check(strtr($s, []));
    check(convert_uuencode($s));
    if ($s !== '') { check(convert_uudecode(convert_uuencode($s))); }
    foreach (["'", ' ', 'a', "\xff", 'abc', "\0..\37", 'a..h', 'g. ', "a..c'\xff", '..', 'a..', '..a', 'z..a', '...', ''] as $mask) {
        check(@trim($s, $mask));
        check(@ltrim($s, $mask));
        check(@rtrim($s, $mask));
    }
    check(trim($s));
    check(ltrim($s));
    check(rtrim($s));
    check(ucwords($s));
    foreach ([' -_', 'a', 'A', 'abc', 'a..c', 'A..Z', '', "\0", "'", "\xff"] as $sep) {
        check(@ucwords($s, $sep));
    }
    if (md5($s) !== $copy) { echo "mutated\n"; }
}

$before = memory_get_peak_usage();
for ($i = 0; $i < 100000; $i++) {
    $s = "  the quick brown cat abc 'q' $i  ";
    base64_decode($s); base64_decode($s, true); bin2hex($s); hex2bin('0a1b2c3d'); str_rot13($s); strtr($s, 'abc', 'xyz');
    strtr($s, ['quick' => 'slow']); convert_uuencode($s); trim($s); rtrim($s, 'a..z '); ucwords($s);
}
echo memory_get_peak_usage() - $before < 8 * 1024 * 1024 ? "flat\n" : "grows\n";
