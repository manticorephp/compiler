<?php
final class R {
    /** @param string[] $tags */
    public function __construct(public string $name, public array $tags, public ?R $next = null) {}
}
function make(int $i): R { return new R('r' . $i, ['t' . $i, 'u'], $i > 0 ? new R('n' . $i, []) : null); }
$s = '';
for ($i = 0; $i < 3; $i++) { $s .= make($i)->name . \count(make($i)->tags) . (make($i)->next?->name ?? '-') . ' '; }
echo $s, "\n";
$m0 = 0;
for ($i = 0; $i < 30000; $i++) { $x = make($i)->name . make($i)->tags[0]; if ($i === 100) { $m0 = memory_get_peak_usage(); } }
echo $x, ' ', memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "grows\n";
final class Ty { public function __construct(public string $kind) {} }
final class Sigs {
    /** @var array<string, Ty> */
    public array $sigs = [];
    public function kindOf(string $n, Ty $dflt): string { return ($this->sigs[$n] ?? $dflt)->kind; }
}
$g = new Sigs();
$g->sigs['f'] = new Ty('int');
echo $g->kindOf('f', new Ty('unknown')), ' ', $g->kindOf('g', new Ty('unknown')), "\n";
