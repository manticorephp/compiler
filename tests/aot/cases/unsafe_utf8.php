<?php
// UTF-8 validation and the ASCII-run scans behind it: every defect at every position near a 16-byte block edge
$good = ["a", "é", "і", "€", "漢", "\u{D7FF}", "\u{E000}", "\u{FFFD}", "😀", "\u{10FFFF}", "\u{800}", "\u{10000}"];
$bad = [
    "\x80", "\xBF", "\xC0\xAF", "\xC1\xBF", "\xE0\x80\xAF", "\xE0\x9F\xBF", "\xED\xA0\x80", "\xED\xBF\xBF",
    "\xF0\x80\x80\xAF", "\xF0\x8F\xBF\xBF", "\xF4\x90\x80\x80", "\xF5\x80\x80\x80", "\xFE", "\xFF",
    "\xC3", "\xE2\x82", "\xF0\x9F\x98", "\xC3a", "\xE2\x82a", "\xF0\x9F\x98a", "\xE2aa", "\xC3\xC3",
];

function show(string $s): string
{
    $out = [(int)mb_check_encoding($s, "UTF-8")];
    $out[] = var_export(mb_detect_encoding($s, ["UTF-8", "ISO-8859-1"], true), true);
    $out[] = var_export(mb_detect_encoding($s, ["ASCII", "UTF-8"], true), true);
    $out[] = var_export(mb_detect_encoding($s, ["UTF-8", "ISO-8859-1"]), true);
    $out[] = var_export(mb_detect_encoding($s), true);
    foreach (["UTF-16LE", "UTF-16", "UTF-32BE", "UTF-32LE", "ISO-8859-1", "UTF-8"] as $to) {
        $out[] = bin2hex(mb_convert_encoding($s, $to, "UTF-8"));
        $out[] = bin2hex(mb_convert_encoding($s, $to, "utf-8"));
        $out[] = bin2hex(mb_convert_encoding($s, $to));
    }
    $out[] = mb_strwidth($s);
    $out[] = mb_strwidth($s, "UTF-8");
    $out[] = mb_strlen($s);
    $out[] = bin2hex(mb_scrub($s));
    $out[] = bin2hex(mb_strtoupper($s));
    return implode(" ", $out);
}

// one line per group: a checksum, the whole text only for the short forms
foreach (array_merge($good, $bad) as $k => $seq) {
    echo $k, " ", show($seq), "\n";
}
foreach ([15, 16, 17, 31, 32, 33] as $len) {
    foreach (array_merge($good, $bad) as $k => $seq) {
        $all = "";
        // the sequence, whole or cut by the end of the string, at each of the last 8 positions
        for ($at = $len - 8; $at < $len; $at++) {
            $s = substr(str_repeat("x", $at) . $seq . str_repeat("y", 8), 0, $len);
            $all .= show($s) . "\n";
            $all .= show(substr(str_repeat("ж", $at), 0, $at) . $seq) . "\n";
        }
        echo $len, ":", $k, " ", crc32($all), "\n";
    }
}
// the ASCII scan stops at the first high byte, wherever it is
$found = "";
for ($at = 0; $at < 40; $at++) {
    $s = substr_replace(str_repeat("q", 40), "\xFF", $at, 1);
    $found .= (int)mb_check_encoding($s, "UTF-8") . mb_strlen($s) . mb_strwidth(substr_replace($s, "é", $at, 1)) . " ";
}
echo $found, "\n";
echo show(""), "\n";
echo crc32(show(str_repeat("The quick brown fox. ", 20))), "\n";
echo crc32(show(str_repeat("Швидка бура лисиця — üñí 漢字 😀. ", 20))), "\n";
var_dump(mb_check_encoding(["a" => "é", "b\xFF" => 1]), mb_check_encoding(["é", ["\xC3"]]));
echo bin2hex(implode(",", mb_convert_encoding(["é", "a\xC3"], "UTF-16LE", "UTF-8"))), "\n";
