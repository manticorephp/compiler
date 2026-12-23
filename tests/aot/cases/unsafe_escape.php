<?php
function inputs(): array
{
    $base = "aZ09 .\\+*?[^]\$()'\"\0\x80\xff\r\n\t&<>=%/-_~;#";
    $out = ['', str_repeat("'", 6000), str_repeat('\\', 6000), str_repeat("\xff", 6000), str_repeat('%41', 2000)];
    foreach ([1, 2, 3, 7, 8, 9, 15, 16, 17, 63, 64, 65, 6000] as $n) {
        $out[] = substr(str_repeat($base, intdiv($n, strlen($base)) + 1), 0, $n);
        $out[] = substr(str_repeat('abcdefgh', intdiv($n, 8) + 1), 0, $n);
    }
    // escapes, percent codes and entities, whole and cut at the end
    foreach (['\\', '\\\\', 'a\\0b\\', '%', '%4', '%41%zz%4G%%41+', '&', '&amp', '&amp;&lt;&gt;&quot;&#039;&#39;&apos;',
        '&#38;&#60;&#62;&#x3C;&#x3e;&#0039;&#x27;&#X27;&#34;&#x22;&#000000039;', '&#65;&#x;&#;&nbsp;&&amp;;&#99999999999;&#38',
        "a  \r\nb \rc\r", str_repeat('x', 75) . '=', str_repeat('x', 80), str_repeat("\xc3\xa9", 40), str_repeat("\xe2\x82\xac", 40),
        str_repeat("\xf0\x9f\x98\x80", 30), "é©ü€ <a href='x'>\"&\"</a>"] as $s) {
        $out[] = $s;
    }
    return $out;
}
function p(string|false $r): void { echo $r === false ? 'false' : strlen($r) . ':' . md5($r), "\n"; }
function check(string $r): void
{
    p($r);
    $k = [$r => 1];
    if (!isset($k[$r]) || ($r === '') !== (strlen($r) === 0)) { echo "bad string\n"; }
}
foreach (inputs() as $s) {
    $copy = md5($s);
    check(quotemeta($s));
    check(stripslashes($s));
    check(stripslashes(addslashes($s)));
    check(addcslashes($s, ''));
    check(addcslashes($s, "a..z"));
    check(addcslashes($s, "\0..\37"));
    check(addcslashes($s, "\0..\xff"));
    check(@addcslashes($s, "'\\\0..A.."));
    check(@addcslashes($s, "z..a"));
    check(quoted_printable_encode($s));
    check(urldecode($s));
    check(rawurldecode($s));
    check(urldecode(urlencode($s)));
    check(rawurldecode(rawurlencode($s)));
    check(htmlspecialchars_decode($s));
    check(htmlspecialchars_decode($s, ENT_QUOTES));
    check(htmlspecialchars_decode($s, ENT_NOQUOTES));
    check(htmlspecialchars_decode($s, ENT_COMPAT));
    check(htmlspecialchars_decode($s, ENT_QUOTES | ENT_HTML5));
    check(htmlspecialchars_decode($s, ENT_NOQUOTES | ENT_HTML5));
    check(htmlspecialchars_decode($s, ENT_QUOTES | ENT_XML1));
    // invalid UTF-8 is not modelled by htmlentities
    if (preg_match('//u', $s) === 1) {
        check(htmlentities($s));
        check(htmlentities($s, ENT_QUOTES));
        check(htmlentities($s, ENT_NOQUOTES));
        check(htmlentities($s, ENT_COMPAT));
    }
    if (md5($s) !== $copy) { echo "mutated\n"; }
}

$before = memory_get_peak_usage();
for ($i = 0; $i < 100000; $i++) {
    $s = "a'b\\c %41 &amp; é <x> $i";
    quotemeta($s); stripslashes($s); addcslashes($s, 'a..z'); quoted_printable_encode($s);
    urldecode($s); htmlspecialchars_decode($s); htmlentities($s);
}
echo memory_get_peak_usage() - $before < 8 * 1024 * 1024 ? "flat\n" : "grows\n";
