<?php
// mb_* on a string whose header remembers "ASCII only" / "valid UTF-8" answers as on one nothing was asked about.
function mk(string $c, int $n): string { $s = ''; for ($i = 0; $i < $n; $i++) { $s .= $c; } return $s; }

function all(string $s, string $nd): string
{
    $o = mb_strlen($s) . ' ' . mb_strwidth($s);
    foreach ([[0, null], [1, 2], [-3, 2], [2, -1], [-2, null], [0, PHP_INT_MAX], [1, PHP_INT_MAX], [5000, 1], [-5000, 3], [3, 0], [-1, -1]] as [$a, $b]) {
        $o .= ' ' . crc32(mb_substr($s, $a, $b));
    }
    foreach ([0, 1, -1, 3, -3] as $at) {
        foreach (['mb_strpos', 'mb_strrpos'] as $f) {
            try {
                $o .= ' ' . var_export($f === 'mb_strpos' ? mb_strpos($s, $nd, $at) : mb_strrpos($s, $nd, $at), true);
            } catch (ValueError $e) {
                $o .= ' !';
            }
        }
    }
    return $o . ' ' . mb_substr_count($s, $nd) . ' ' . count(mb_str_split($s)) . ' ' . crc32(mb_strtoupper($s));
}

foreach (['a', 'ab c', 'é', 'aé', '漢字x', '😀é', "\xFF", "é\xC3", "a\x80\x80", "\xE2\x82"] as $c) {
    // 1016 and 2032 bytes sit at the word counter's batch edge
    foreach ([1, 3, 7, 8, 9, 17, 127, 254, 1016, 1100, 2040] as $n) {
        $s = mk($c, $n);
        $nd = substr($s, 0, strlen($c));
        $first = all(mk($c, $n), $nd);
        $r1 = all($s, $nd);
        mb_check_encoding($s, 'UTF-8');
        mb_check_encoding($nd, 'UTF-8');
        $r2 = all($s, $nd);
        echo $n, $r1 === $first && $r2 === $first ? ' ok ' : ' DIFFER ', $first, "\n";
    }
}
foreach (['', 'x', 'abc'] as $s) {
    foreach ([0, 1, 3, 4, -1, -3, -4] as $at) {
        try { echo var_export(mb_strpos($s, 'c', $at), true), ' '; } catch (ValueError $e) { echo '! '; }
    }
    echo mb_strlen($s), '[', mb_substr($s, 1), "]\n";
}
