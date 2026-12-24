<?php
// mb_ search and slicing: the byte-level search (needle keyed on its last byte) and the UTF-8 case fold
function p(mixed $r): void { echo is_string($r) ? strlen($r) . ':' . md5($r) : var_export($r, true), "\n"; }
function t(callable $f): void { try { p($f()); } catch (ValueError $e) { echo $e->getMessage(), "\n"; } }
function all(string $h, string $n, int $o): void {
    t(fn() => mb_strpos($h, $n, $o));
    t(fn() => mb_strrpos($h, $n, $o));
    t(fn() => mb_stripos($h, $n, $o));
    t(fn() => mb_strripos($h, $n, $o));
}
$u = "Швидка бура лисиця стрибає через ледачого пса — üñí ẞ ß ΣΑΣ Ǆ İ ſ 𝐀𐐀. ";
$long = str_repeat($u, 40) . 'кінець';
$hay = [
    '', 'a', 'abcABC', 'ааааааааааааааааааааб', $u, $long,
    "Kelvin \u{212A} \u{212B} \u{023A} kå",           // folds that change the byte length
    "bad\xffтекст\xd0", "\xd0\xd0\xb0\xd0\xb0",       // invalid and truncated UTF-8
    str_repeat('x', 15) . "\xd0", str_repeat('ї', 8) . "\xe2\x80",
];
$needles = ['', 'a', 'B', 'а', 'ААб', 'КІНЕЦЬ', 'кінець', 'ẞ', 'ß', 'σας', 'ǆ', 'i̇', 'S', '𝐀𐐨', 'k', 'å', "\xd0", "\xff", str_repeat('а', 30)];
foreach ($hay as $i => $h) {
    foreach ($needles as $j => $n) {
        ob_start();
        $copy = md5($h);
        foreach ([0, 3, -3, mb_strlen($h), -mb_strlen($h)] as $o) { all($h, $n, $o); }
        all($h, $n, mb_strlen($h) + 1);
        all($h, $n, -mb_strlen($h) - 1);
        t(fn() => mb_substr_count($h, $n));
        t(fn() => mb_stristr($h, $n));
        t(fn() => mb_strrichr($h, $n, true));
        t(fn() => mb_strstr($h, $n));
        if (md5($h) !== $copy) { echo "mutated\n"; }
        echo "$i $j ", md5((string) ob_get_clean()), "\n";
    }
}
// the byte search under strpos / substr_count / str_replace, matches at every alignment
foreach ([1, 7, 16, 17, 63, 64, 65, 200] as $pad) {
    ob_start();
    foreach (['ab', 'аб', 'кінець', 'aab', "a\0b", 'ba', "\r\n", 'zz ', $pad . 'q'] as $n) {
        $h = str_repeat('a', $pad) . $n . str_repeat('а', $pad) . $n;
        p(strpos($h, $n)); p(strpos($h, $n, -strlen($n))); p(substr_count($h, $n)); p(str_replace($n, '#', $h));
        p(strpos(substr($h, 0, -1), $n, $pad + 1));
    }
    echo "pad $pad ", md5((string) ob_get_clean()), "\n";
}
// far seeks on a string not yet checked, well-formed and not
foreach (['', "\xd0", "\x80", "\xe2\x80"] as $tail) {
    foreach (['ї', 'a', '€б', '𝐀'] as $k => $unit) {
        ob_start();
        foreach ([255, 256, 300, 1000] as $at) {
            $s = str_repeat($unit, 1200) . $tail . str_repeat('я', 40);
            p(mb_substr($s, $at, 7)); p(mb_substr(substr($s, 0), -$at, $at)); p(mb_substr($s . 'z', $at));
        }
        echo "seek ", bin2hex($tail), " $k ", md5((string) ob_get_clean()), "\n";
    }
}
// a needle whose last byte is frequent: past the false starts the search changes method
foreach ([10, 100, 1000] as $k) {
    $h = str_repeat('see the tree here ', $k) . 'needle' . str_repeat(' e', $k) . 'needle';
    p(strpos($h, 'needle')); p(substr_count($h, 'needle')); p(mb_strpos($h, 'needle', 7)); p(strpos($h, str_repeat('e ', 40) . 'needle'));
}
// a needle that wears out the first byte's false starts, then the last byte's
foreach (['qqz', 'aab', 'abaab', "\xd0\xb0q"] as $n) {
    foreach ([5, 20, 100, 1000] as $k) {
        $h = str_repeat($n[0] . $n[0] . ' ', $k) . str_repeat(substr($n, -1) . 'x', $k) . $n . str_repeat($n[0], $k) . $n;
        p(strpos($h, $n)); p(substr_count($h, $n)); p(strpos($h, $n . '!'));
    }
}
// other encodings go through the decoder
foreach (['UTF-16LE', 'UTF-32BE', 'ISO-8859-1', 'Windows-1251'] as $enc) {
    $to = fn(string $s): string => mb_convert_encoding($s, $enc, 'UTF-8');
    $h = $to($enc === 'ISO-8859-1' ? 'Été à côté, ÉTÉ' : 'Кіт і пес, КІТ');
    $n = $to($enc === 'ISO-8859-1' ? 'été' : 'кіт');
    echo $enc, ' ';
    foreach ([0, 2, -4] as $o) {
        echo var_export(mb_strpos($h, $n, $o, $enc), true), ' ', var_export(mb_strrpos($h, $n, $o, $enc), true), ' ',
            var_export(mb_stripos($h, $n, $o, $enc), true), ' ', var_export(mb_strripos($h, $n, $o, $enc), true), ' ';
    }
    echo mb_substr_count($h, $n, $enc), ' ', bin2hex((string) mb_substr($h, 4, 3, $enc)), ' ', bin2hex(mb_str_pad($n, 7, $n, STR_PAD_BOTH, $enc)), "\n";
}
