<?php
// json_encode of a string whose header remembers "valid UTF-8" answers as before anything was asked of it, and refuses it again after a change.
function mk(string $c, int $n): string { $s = ''; for ($i = 0; $i < $n; $i++) { $s .= $c; } return $s; }
foreach (['a/"', 'é/', "\u{2028}é\u{2029}\u{20AC}<", "😀\n\\\t\x01/", '漢字', "\xFF", "é\xE2", "\xC3"] as $c) {
    foreach ([1, 5, 30] as $n) {
        foreach ([0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE] as $fl) {
            $s = mk($c, $n);
            $a = json_encode($s, $fl);
            mb_check_encoding($s, 'UTF-8');
            $b = json_encode($s, $fl);
            $k = json_encode([$s => [$s]], $fl);
            $s .= "\xFF";
            echo $a === $b ? '' : 'DIFFER ', $n === 1 ? var_export($b, true) : crc32((string)$b), ' ', crc32((string)$k), ' ', crc32((string)json_encode($s, $fl)), "\n";
        }
    }
}
