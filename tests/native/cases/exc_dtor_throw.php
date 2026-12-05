<?php
// Destructors that throw: at scope exit (chained in php order), at unset, at reassignment, from a member, from a
// nested destructor, at a return with a held value, inside a local try, from a temp, in a loop, and at shutdown (uncaught).
class D {
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; throw new RuntimeException("from " . $this->n); }
}
class Quiet {
    public function __construct(public string $n) {}
    public function __destruct() { echo "quiet {$this->n}\n"; }
}
class Holder {
    public ?D $d = null;
    public function __construct(public string $n) {}
    public function __destruct() { echo "holder {$this->n}\n"; }
}
class Outer {
    public function __construct(public string $n) {}
    public function __destruct() { echo "outer {$this->n}\n"; $in = new D("inner-of-" . $this->n); echo "outer end\n"; }
}
function show(Throwable $e): void {
    echo "caught ", get_class($e), ": ", $e->getMessage(), "\n";
    $p = $e->getPrevious();
    while ($p !== null) { echo "  prev ", get_class($p), ": ", $p->getMessage(), "\n"; $p = $p->getPrevious(); }
}
function two(): void { $a = new D("a"); $q = new Quiet("q"); $b = new D("b"); echo "two body\n"; }
function reassign(): void { $d = new D("r1"); $d = new D("r2"); echo "unreached\n"; }
function member(): void { $h = new Holder("h"); $h->d = new D("m"); echo "member body\n"; }
function nested(): void { $o = new Outer("o"); echo "nested body\n"; }
function ret(): string { $d = new D("ret"); $q = new Quiet("ret-q"); return str_repeat("x", 3); }
function localCatch(): void {
    try { $d = new D("lc"); unset($d); echo "unreached\n"; } catch (RuntimeException $e) { echo "local "; show($e); }
    echo "after local\n";
}
function temp(): void { new D("temp"); echo "unreached\n"; }
function loop(): void { for ($i = 0; $i < 3; $i++) { try { $d = new D("loop$i"); unset($d); } catch (Exception $e) { echo "l", $i, " ", $e->getMessage(), "\n"; } } }
echo "-- two\n";
try { two(); } catch (Exception $e) { show($e); }
echo "-- reassign\n";
try { reassign(); } catch (Exception $e) { show($e); }
echo "-- member\n";
try { member(); } catch (Exception $e) { show($e); }
echo "-- nested\n";
try { nested(); } catch (Exception $e) { show($e); }
echo "-- ret\n";
try { ret(); } catch (Exception $e) { show($e); }
echo "-- localCatch\n";
try { localCatch(); } catch (Exception $e) { show($e); }
echo "-- temp\n";
try { temp(); } catch (Exception $e) { show($e); }
echo "-- loop\n";
try { loop(); } catch (Exception $e) { show($e); }
$g2 = new D("g2");
echo "end\n";
