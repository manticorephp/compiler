<?php
// A `[]` local handed by reference to a docblock-typed param takes that param's type: no cell copy in and out per call.
final class T { public function __construct(public string $k) {} }
final class N { public ?T $t = null; public function __construct(public int $v, public array $kids = []) { if ($v % 3 === 0) { $this->t = new T("t"); } } }
final class S {
    /**
     * @param array<string, bool> $cand
     * @param array<string, T> $observed
     * @param array<string, bool> $conflict
     * @param array<string, string> $shape
     */
    private function at(N $n, array $cand, array &$observed, array &$conflict, array &$shape): void
    {
        $k = 'k' . ($n->v % 50);
        if (!isset($cand[$k]) || isset($conflict[$k])) { return; }
        if (!isset($observed[$k])) { $observed[$k] = $n->t ?? new T($k); $observed[$k . "n"] = $n->t; $shape[$k] = 'v'; }
        elseif ($n->v % 7 === 0) { unset($observed[$k]); $conflict[$k] = true; }
    }
    /**
     * @param array<string, bool> $cand
     * @param array<string, T> $observed
     * @param array<string, bool> $conflict
     * @param array<string, string> $shape
     */
    private function collect(N $n, array $cand, array &$observed, array &$conflict, array &$shape): void
    {
        $this->at($n, $cand, $observed, $conflict, $shape);
        foreach ($n->kids as $ch) { $this->collect($ch, $cand, $observed, $conflict, $shape); }
    }
    /** @param N[] $nodes */
    public function run(array $nodes, bool $verify): int
    {
        $cand = [];
        for ($i = 0; $i < 50; $i++) { $cand['k' . $i] = true; }
        /** @var array<string, T> */
        $observed = [];
        $conflict = [];
        $shape = [];
        /** @var array<string, T> */
        $vObserved = [];
        $vConflict = [];
        $vShape = [];
        if ($verify) {
            foreach ($nodes as $n) { $this->collect($n, $cand, $vObserved, $vConflict, $vShape); }
        }
        foreach ($nodes as $n) { $this->at($n, $cand, $observed, $conflict, $shape); }
        foreach ($observed as $fk => $t) {
            if (isset($conflict[$fk . 'x'])) { $conflict[$fk] = true; unset($observed[$fk]); }
        }
        $observed['zz'] = $observed['k1'] ?? new T('zz');
        return \count($observed) + \count($conflict) + \count($shape) + \count($vObserved);
    }
}
$nodes = [];
for ($i = 0; $i < 3000; $i++) { $nodes[] = new N($i, $i % 10 === 0 ? [new N($i + 1)] : []); }
echo (new S())->run($nodes, true), "\n";
