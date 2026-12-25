<?php
// preg_* under /u on a string the header calls valid (no second scan) answers as on one never scanned, and refuses it after a change.
function mk(string $c, int $n): string { $s = ''; for ($i = 0; $i < $n; $i++) { $s .= $c; } return $s; }

function all(string $s): string
{
    $o = '';
    foreach (['/./u', '/\w+$/u', '/\X/u', '/^/u', '/(?<=.)b/u', '/x*/u', '/\xC3/'] as $p) {
        foreach ([0, 1, 2, 3, -1, -2, 500] as $at) {
            $r = preg_match($p, $s, $m, PREG_OFFSET_CAPTURE, $at);
            $o .= ' ' . var_export($r, true) . ($r === 1 ? '@' . $m[0][1] . ':' . bin2hex(substr($m[0][0], 0, 6)) : '') . '/' . preg_last_error();
        }
        $o .= ' ' . var_export(preg_match_all($p, $s), true) . md5((string)preg_replace($p, '-', $s)) . count(preg_split($p, $s) ?: []) . "\n";
    }
    return $o;
}

foreach (['ab', 'é', 'aé', '漢b', '😀b', "\xFF", "aé\xC3", "\xE2\x82"] as $c) {
    foreach ([1, 4, 40] as $n) {
        $s = mk($c, $n);
        $first = all(mk($c, $n));
        preg_match('/./u', $s);
        $second = all($s);
        mb_check_encoding($s, 'UTF-8');
        $third = all($s);
        echo $n, $first === $second && $first === $third ? ' ok ' : ' DIFFER ', md5($first), "\n";
        // each change after a match that taught the header
        preg_match('/./u', $s);
        $s .= "\xC3";
        echo var_export(preg_match('/.$/u', $s), true), preg_last_error();
        $t = mk($c, $n) . 'zz';
        preg_match('/./u', $t);
        $t[strlen($t) - 1] = "\xF0";
        echo var_export(preg_match('/.$/u', $t), true), preg_last_error(), var_export(preg_match_all('/./u', $t), true), var_export(preg_replace('/./u', '', $t), true), "\n";
    }
}
echo all('aé');
