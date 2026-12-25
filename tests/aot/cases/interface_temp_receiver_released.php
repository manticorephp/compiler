<?php
// `f()->m()` where f() is typed by an interface without m() must release the temporary.
interface BC {}
class Builder implements BC { public static int $n = 0; public int $id = 1; public function __destruct() { Builder::$n++; } public function first(): mixed { return null; } }
class Rel implements BC { public int $id = 2; public function __call($m, $p) { return null; } }
class Model {
    private ?Builder $kept = null;
    /** @return BC */
    public function query(int $i) { return $i < 0 ? new Rel() : new Builder(); }
    /** @return BC */
    public function held() { return $this->kept ??= new Builder(); }
    public function call(): mixed { return $this->query(1)->first(); }
    public function prop(): mixed { return $this->query(1)->id; }
    public function local(): mixed { $q = $this->query(1); return $q->first(); }
    public function borrowed(): mixed { $this->held()->first(); return $this->held()->id; }
}
function run(string $n, Closure $f): void { Builder::$n = 0; for ($i = 0; $i < 100; $i++) { $f(); } echo "$n ", Builder::$n, "\n"; }
run('call', fn () => (new Model())->call());
run('prop', fn () => (new Model())->prop());
run('local', fn () => (new Model())->local());
run('borrowed', fn () => (new Model())->borrowed());
