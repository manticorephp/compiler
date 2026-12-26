<?php
// === / !== / match / switch of a runtime string against literals of every short length and past it
$lits = ['a', 'ab', 'abc', 'abcd', 'abcde', 'abcdef', 'abcdefg', 'abcdefgh', 'abcdefghi', 'abcdefghijklmnopq', '', "\xff\x00z"];
$subjects = [];
foreach (explode(',', 'a,ab,abc,abcd,abcde,abcdef,abcdefg,abcdefgh,abcdefghi,abcdefghijklmnopq,abcdefgX,Xbcdefgh,b') as $s) {
    $subjects[] = $s;
    $subjects[] = substr($s . '!', 0, -1);
}
$subjects[] = substr('x', 1);
$subjects[] = chr(255) . chr(0) . 'z';
function bits(string $s): string
{
    $r = '';
    $r .= $s === 'a' ? 1 : 0;
    $r .= $s === 'ab' ? 1 : 0;
    $r .= $s === 'abc' ? 1 : 0;
    $r .= 'abcd' === $s ? 1 : 0;
    $r .= $s === 'abcde' ? 1 : 0;
    $r .= $s === 'abcdef' ? 1 : 0;
    $r .= $s === 'abcdefg' ? 1 : 0;
    $r .= $s === 'abcdefgh' ? 1 : 0;
    $r .= $s === 'abcdefghi' ? 1 : 0;
    $r .= $s === 'abcdefghijklmnopq' ? 1 : 0;
    $r .= $s === '' ? 1 : 0;
    $r .= $s === "\xff\x00z" ? 1 : 0;
    $r .= $s !== 'a' ? 1 : 0;
    $r .= $s !== 'abcdefgh' ? 1 : 0;
    return $r;
}
function pick(string $s): string
{
    $m = match ($s) { 'a' => 'A', 'abc' => 'C', 'abcdefgh' => 'H', 'abcdefghi' => 'I', default => '-' };
    switch ($s) {
        case 'ab': return $m . 'B';
        case 'abcdefg': return $m . 'G';
        case '': return $m . 'E';
    }
    return $m;
}
foreach ($subjects as $s) echo bin2hex($s), ' ', bits($s), ' ', pick($s), "\n";
$mixed = [null, 1, 'a', 'abc', false, 0.0];
foreach ($mixed as $v) echo $v === 'a' ? 1 : 0, $v !== 'abc' ? 1 : 0, ' ';
echo "\n", (new DateTime('2026-12-26 10:11:12.345678', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u[Z] \Y{}~@`^_|'), "\n";
