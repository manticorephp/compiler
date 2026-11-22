<?php
final class Site { public function __construct(public int $col) {} }
function at(array $sites, string $line): string {
    $o = '';
    foreach ($sites as $s) {
        $i = $s->col - 1;
        if (($line[$i] ?? '') === '"') { $i++; }
        $o .= ($line[$i] ?? '?') . ($line[$i + 50] ?? '-');
    }
    return $o;
}
echo at([new Site(1), new Site(3), new Site(40)], 'ab"cd'), "\n";
