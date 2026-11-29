<?php
// Native: `$e = $this->p ?? $d` (a nullable Closure / array property, a local default) keeps the default alive until exit.
// issue: #840
// @native
class H { public function __construct(public string $n) {} public function __destruct() { echo "drop {$this->n}\n"; } }
class F {
    public ?Closure $h = null;
    public function c($r) { $d = fn () => $r->n; $e = $this->h ?? $d; return $e(); }
    public function a($r) { $d = [$r]; $e = $this->h ?? $d; return 1; }
}
$f = new F();
foreach (['c', 'a'] as $m) { $h = new H($m); $f->$m($h); unset($h); echo "== $m\n"; }
echo "end\n";
