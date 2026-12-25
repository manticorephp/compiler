<?php
// The 16-byte block ops under strpos / substr_count / str_replace of one byte: every match position, every length 0..40.
$all = '';
for ($n = 0; $n <= 40; $n++) {
    $none = str_repeat('.', $n);
    $all .= json_encode([strpos($none, 'x'), substr_count($none, 'x'), str_replace('x', 'y', $none) === $none]);
    for ($at = 0; $at < $n; $at++) {
        $one = substr_replace($none, 'x', $at, 1);
        $r = str_replace('x', "\xff", $one, $c);
        $all .= strpos($one, 'x') . ',' . substr_count($one, 'x') . ',' . $c . ',' . bin2hex($r) . ';';
        // a second match after it, and an offset past the first
        $two = substr_replace($one, 'x', $n - 1, 1);
        $all .= strpos($two, 'x') . ',' . json_encode(strpos($two, 'x', $at + 1)) . ',' . substr_count($two, 'x') . ','
            . substr_count($two, 'x', $at) . ',' . str_replace('x', '-', $two) . ';';
    }
    $full = str_repeat('x', $n);
    $all .= json_encode(strpos($full, 'x')) . substr_count($full, 'x') . str_replace('x', 'y', $full) . "\n";
    if ($n % 10 === 0) {
        echo $n, ' ', strlen($all), ' ', md5($all), "\n";
    }
}
echo $all === '' ? 'empty' : substr($all, 0, 60), "\n";
// long: past the 64 bytes find_byte scans itself, and more than 255 matches
foreach ([63, 64, 65, 79, 80, 81, 200, 6000] as $n) {
    foreach (["\0", "\x7f", "\x80", "\xff", 'x'] as $b) {
        $s = str_repeat('.', $n) . $b . str_repeat('.', 30) . $b;
        $f = str_repeat($b, $n);
        echo $n, ' ', strpos($s, $b), ' ', strrpos($s, $b), ' ', substr_count($s, $b), ' ', substr_count($f, $b), ' ',
            md5(str_replace($b, '#', $s)), ' ', md5(str_replace($b, '#', $f)), ' ', json_encode(strpos($s, 'y')), "\n";
    }
}
