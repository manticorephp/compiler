<?php
// A by-ref return read as a value: every reader takes exactly one count, whatever storage the address names (a
// property, a local of the callee, a parameter, a static), and a discarded one gives it back.
class Q
{
    public string $s;
    public static string $st = '';
    public function __construct(int $n) { $this->s = str_repeat('q', $n); self::$st = str_repeat('t', $n); }
    public function &prop(): string { return $this->s; }
    public function &local(): string { $x = str_repeat('m', 3000); return $x; }
    public static function &stat(): string { return self::$st; }
    public static function &slocal(): string { $x = str_repeat('n', 3000); return $x; }
}

function &fprop(Q $q) { return $q->s; }
function &flocal() { $x = str_repeat('l', 3000); return $x; }
function &fparam(string $p) { return $p; }
function &farr() { $x = [str_repeat('a', 3000)]; return $x; }
function &fobj() { $x = new Q(3000); return $x; }
function pass(Q $q): string { return fprop($q); }
function passLocal(): string { return flocal(); }

/** @param callable(int): int $f */
function flat(string $name, callable $f): void
{
    $sum = 0;
    for ($i = 0; $i < 200; $i++) { $sum += $f($i); }
    $before = memory_get_peak_usage();
    for ($i = 0; $i < 20000; $i++) { $sum += $f($i); }
    $grown = memory_get_peak_usage() - $before;
    echo $name, ' ', $sum, ' ', $grown < 12000000 ? 'flat' : 'grew', "\n";
}

$q = new Q(3000);
flat('function discard', function (int $i) use ($q): int { fprop($q); flocal(); fparam($q->s); farr(); fobj(); return 1; });
flat('method discard', function (int $i) use ($q): int { $q->prop(); $q->local(); Q::stat(); Q::slocal(); return 1; });
flat('function argument', fn (int $i): int => strlen(fprop($q)) + strlen(flocal()) + strlen(fparam($q->s)) + count(farr()));
flat('method argument', fn (int $i): int => strlen($q->prop()) + strlen($q->local()) + strlen(Q::stat()) + strlen(Q::slocal()));
flat('function concat', fn (int $i): int => strlen(fprop($q) . flocal() . fparam($q->s)));
flat('method concat', fn (int $i): int => strlen($q->prop() . $q->local() . Q::stat() . Q::slocal()));
flat('function assign', function (int $i) use ($q): int {
    $a = fprop($q); $b = flocal(); $c = fparam($q->s); $d = farr(); $e = fobj();
    $a .= 'x';
    return strlen($a) + strlen($b) + strlen($c) + strlen($d[0]) + strlen($e->s);
});
flat('method assign', function (int $i) use ($q): int {
    $a = $q->prop(); $b = $q->local(); $c = Q::stat(); $d = Q::slocal();
    $b .= 'x';
    return strlen($a) + strlen($b) + strlen($c) + strlen($d);
});
flat('conditional', function (int $i) use ($q): int {
    $a = $i % 2 ? fprop($q) : flocal();
    $b = $i % 2 ? $q->prop() : $q->local();
    return strlen($a) + strlen($b);
});
flat('return, element', function (int $i) use ($q): int {
    $a = [fprop($q), flocal(), $q->prop(), $q->local()];
    return strlen(pass($q)) + strlen(passLocal()) + strlen($a[0]) + strlen($a[1]) + strlen($a[3]);
});
flat('echo', function (int $i) use ($q): int { ob_start(); echo fprop($q), flocal(), $q->prop(), $q->local(); return strlen(ob_get_clean()); });
echo strlen($q->s), ' ', $q->s[2999], ' ', strlen(Q::$st), "\n";
