<?php
// Native backend: an array<string, bool[]> parameter converts only its outer level, so the inner lists keep cell words and read as true.
// issue: #784
// @native
final class P { public function __construct(public bool $byRef) {} }
final class MS {
    /** @param array<string, bool[]> $m */
    public function __construct(private array $m) { $d = $this->m['f']; echo $d[0] ? 'T' : 'F', $d[1] ? 'T' : 'F', "\n"; }
}
/** @param list<mixed> $ps */
function run(array $ps): MS { $mask = []; foreach ($ps as $p) { $mask[] = $p->byRef; } $all = []; $all['f'] = $mask; return new MS($all); }
run([new P(false), new P(true)]);
