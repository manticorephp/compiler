<?php
// Objects created and dropped by inlined methods (retain / release fast paths) are freed.
final class Node { public ?Node $next = null; public string $tag; public function __construct(public int $v) { $this->tag = 'n' . $v; }
    public function link(?Node $n): Node { $this->next = $n; return $this; } public function val(): int { return $this->v; } }
function build(int $n): ?Node { $h = null; for ($i = 0; $i < $n; $i++) { $h = (new Node($i))->link($h); } return $h; }
function walk(?Node $h): int { $s = 0; while ($h !== null) { $s += $h->val(); $h = $h->next; } return $s; }
$t = 0;
for ($r = 0; $r < 5; $r++) { $t += walk(build(20000)); }
$m1 = memory_get_peak_usage();
for ($r = 0; $r < 50; $r++) { $t += walk(build(20000)); }
echo $t, " ", ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat" : "LEAK", "\n";
