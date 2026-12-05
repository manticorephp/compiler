<?php
// a by-ref typed-element method unsets and appends; the caller's erased local is converted in and boxed back per call
final class T { public function __construct(public string $n) {} }
final class S {
    /** @param array<string,T> $obs */
    private function step(array &$obs, int $r): void {
        unset($obs["k" . ($r - 1) . "a"]);
        $obs["k{$r}a"] = new T("a$r");
        $obs["k{$r}b"] = new T("b$r");
    }
    public function run(int $z): void {
        $obs = [];
        for ($r = 1; $r <= 40; $r++) { $this->step($obs, $r); }
        if ($z > 100) { $obs["z$z"] = 1; }
        echo count($obs), "\n";
        foreach ($obs as $k => $t) { echo $k, '=', $t->n, ' '; }
        echo "\n";
    }
}
(new S)->run(count($argv));
