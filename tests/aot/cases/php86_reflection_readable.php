<?php
// PHP 8.6 ReflectionProperty::isReadable() / isWritable(), and asymmetric set visibility in reflection.
class A {
    public $pu = 1; protected $pr = 2; private $pv = 3;
    public int $ut; public readonly int $ro; public readonly int $roi;
    public private(set) int $ps = 1; public protected(set) int $pt = 1; protected private(set) int $ppr = 1;
    private private(set) int $pp = 1; protected protected(set) int $qq = 1;
    public public(set) readonly int $pubro; protected readonly int $zr; public private(set) readonly int $pz;
    public int $vg { get => 1; }
    public int $vs { set { } }
    public int $hb = 1 { get => $this->hb; set { $this->hb = $value; } }
    public int $hu { get => $this->hu; }
    public static $sp = 1; private static $spv = 1; public private(set) static int $sps = 1;
    public int $un = 5;
    public function __construct() { $this->roi = 1; }
}
class B extends A {}
class U {}
class P { protected $a = 1; }
class C extends P { public function __construct(public private(set) int $m = 1, private(set) int $k = 1, public readonly int $n = 2) {} }
class C2 extends P { protected $a = 2; }
class Sib extends P {}
class M { public private(set) int $p = 1; public readonly int $r; private $x = 1; public int $z; public int $vg { get => 1; }
    public function __get($n) { echo "get($n) "; return 1; } public function __set($n, $v) {} }
class N { private $x = 1; public $y = 2; public function __get($n) { return 1; } }
class F { private $x = 1; public function __isset($n) { return false; } public function __get($n) { return 1; } }
class Y { private $x = 1; public function __isset($n) { echo "isset($n) "; return true; } public function __get($n) { return 1; } }
class G { private $x = 1; public function __isset($n) { return true; } }
class S { private $x = 1; public $y = 2; public function __set($n, $v) {} }

function t(ReflectionProperty $r, ?string $s, ?object $o = null): void {
    try { echo (int)$r->isReadable($s, $o), (int)$r->isWritable($s, $o), ' '; }
    catch (Throwable $e) { echo get_class($e), ':', $e->getMessage(), ' '; }
}

$a = new A;
unset($a->un);
foreach (['pu', 'pr', 'pv', 'ut', 'ro', 'roi', 'ps', 'pt', 'ppr', 'pp', 'qq', 'pubro', 'zr', 'pz', 'vg', 'vs', 'hb', 'hu', 'sp', 'spv', 'sps', 'un'] as $p) {
    $r = new ReflectionProperty('A', $p);
    echo "$p m=", $r->getModifiers(), " ps=", (int)$r->isPrivateSet(), " pt=", (int)$r->isProtectedSet(), " v=", (int)$r->isVirtual(), " f=", (int)$r->isFinal(), "\n";
    foreach ([null, 'A', 'B', 'U', '\\a', 'Nope'] as $s) {
        echo '  ', $s ?? 'null', ': ';
        t($r, $s);
        t($r, $s, $a);
        t($r, $s, new B);
        echo "\n";
    }
    echo '  wrong: '; t($r, null, new U); t($r, 'Nope', new U); echo "\n";
}
foreach ([['P', 'a', 'C'], ['P', 'a', 'C2'], ['C', 'a', 'P'], ['C2', 'a', 'P'], ['C2', 'a', 'Sib'], ['C2', 'a', 'C2'],
          ['C', 'm', null], ['C', 'm', 'C'], ['C', 'k', null], ['C', 'n', null]] as [$c, $p, $s]) {
    $r = new ReflectionProperty($c, $p);
    echo "$c.$p ", $s ?? 'null', ': ', $r->getModifiers(), ' ';
    t($r, $s);
    echo "\n";
}
foreach ([['M', 'p'], ['M', 'r'], ['M', 'x'], ['M', 'z'], ['M', 'vg'], ['N', 'x'], ['N', 'y'], ['F', 'x'], ['Y', 'x'], ['G', 'x'], ['S', 'x'], ['S', 'y']] as [$c, $p]) {
    $r = new ReflectionProperty($c, $p);
    echo "$c.$p: ";
    t($r, null);
    t($r, null, new $c);
    t($r, $c, new $c);
    echo "\n";
}
