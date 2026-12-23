<?php
// preg loops over /u subjects: empty matches must step whole characters, the
// subject is validated once, bad UTF-8 and mid-character offsets still error.
function show(string $label, mixed $v): void
{
    echo $label, ' ', json_encode($v, JSON_UNESCAPED_UNICODE), ' err=', preg_last_error(), "\n";
}

$s = "aї€😀b";
$pats = ['//u', '/x*/u', '/ї*/u', '/(?=€)/u', '/|a/u', '/b|/u', '/\b/u', '/(?<=ї)/u', '/a\K/u'];
foreach ($pats as $p) {
    echo $p, "\n";
    $n = preg_match_all($p, $s, $m);
    show('all', [$n, $m]);
    $n = preg_match_all($p, $s, $m, PREG_SET_ORDER);
    show('set', [$n, $m]);
    $n = preg_match_all($p, $s, $m, PREG_OFFSET_CAPTURE);
    show('off', [$n, $m]);
    show('rep', [preg_replace($p, '-', $s, -1, $c), $c]);
    show('lim', preg_replace($p, '-', $s, 2));
    show('cb', preg_replace_callback($p, fn($m) => "<{$m[0]}>", $s, -1, $c));
    show('split', preg_split($p, $s));
    show('splitn', preg_split($p, $s, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE));
    show('split3', preg_split($p, $s, 3, PREG_SPLIT_DELIM_CAPTURE));
}

// the callback reassigns and mutates the source variable
$src = str_repeat("ї,", 4);
show('reassign', [preg_replace_callback('/,/u', function ($m) use (&$src) {
    $src = "\xff\xfe" . $src;
    return ';';
}, $src), strlen($src)]);

// invalid UTF-8 after valid matches
$bad = "ї,ї,\xff,ї";
show('bad all', [preg_match_all('/,/u', $bad, $m), $m]);
show('bad alln', [preg_match_all('/(?<c>,)/u', $bad, $m), $m]);
show('bad rep', preg_replace('/,/u', ';', $bad));
show('bad cb', preg_replace_callback('/,/u', fn($m) => ';', $bad));
show('bad split', preg_split('/,/u', $bad));
echo preg_last_error_msg(), "\n";

// offsets: inside a character (2, 4, 7), on a boundary, from the end, out of range
foreach ([2, 4, 7, 3, -1, -4, -5, -11, -100, 11, 12] as $off) {
    show("off$off all", [preg_match_all('/./u', $s, $m, PREG_PATTERN_ORDER, $off), $m]);
    show("off$off named", [preg_match_all('/(?<c>.)/u', $s, $m, PREG_SET_ORDER, $off), $m]);
    show("off$off one", [preg_match('/./u', $s, $m, 0, $off), $m]);
    show("off$off test", preg_match('/./u', $s, offset: $off));
    show("off$off bytes", [preg_match_all('/./', 'abc', $m, PREG_PATTERN_ORDER, $off), $m]);
}
echo preg_last_error_msg(), "\n";

// without /u an empty match steps one byte
show('bytes', [bin2hex((string) preg_replace('//', '-', "їa")), preg_match_all('//', "їa")]);
