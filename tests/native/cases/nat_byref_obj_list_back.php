<?php
// An object list written back through a bare by-ref array param reads as objects again in the caller.
class R { public function __construct(public int $fd) {} }
function idr(R $s): R { return $s; }
function rewrite(array &$read): int { $nr = []; foreach ($read as $s) { $nr[] = idr($s); } $read = $nr; return count($nr); }
function clear(array &$read): void { $out = []; $read = $out; }
$b = new R(7);
$r = [$b];
echo rewrite($r), ' ', $r[0]->fd, ' ', $r[0] instanceof R ? 'R' : '-', "\n";
echo rewrite($r), ' ', $r[0]->fd, "\n";
foreach ($r as $e) { echo "elem ", $e->fd, "\n"; }
clear($r);
echo count($r), "\n";
