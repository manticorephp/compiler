<?php
// @nbe-check
// Every reference box names the kind of its value (docs/design/native/references.md §2.2): NBE_CHECK traps a wrong one.
class P { public function __construct(public string $n) {} }
class C {
    public static int $i = 1;
    public static float $f = 1.5;
    public static bool $b = true;
    public static string $s = "s";
    /** @var int[] */
    public static array $a = [1];
    public static ?P $o = null;
}
class Q { public int $i = 0; public bool $b = false; public string $s = ""; }

// a function static
function si(): int { static $n = 0; $n += 2; return $n; }
function sf(): float { static $n = 0.5; $n *= 3.0; return $n; }
function sb(): bool { static $n = false; $n = !$n; return $n; }
function ss(): string { static $n = "x"; $n .= "y"; return $n; }
function sa(): int { static $n = [1]; $n[] = 2; return count($n); }
function so(): string { static $n = null; $n ??= new P("st"); $n->n .= "+"; return $n->n; }
for ($z = 0; $z < 2; $z++) {
    var_dump(si(), sf(), sb(), ss(), sa(), so());
}

// a global
$gi = 1; $gf = 1.5; $gb = false; $gs = "g"; $ga = [1, 2]; $go = new P("g");
function gi(): void { global $gi; $gi += 5; }
function gf(): void { global $gf; $gf += 0.25; }
function gb(): void { global $gb; $gb = !$gb; }
function gs(): void { global $gs; $gs .= "!"; }
function ga(): void { global $ga; $ga[] = 3; }
function go(): void { global $go; $go = new P("g2"); }
gi(); gf(); gb(); gs(); ga(); go();
var_dump($gi, $gf, $gb, $gs, $ga, $go->n, $GLOBALS['gb'], $GLOBALS['gi']);

// a static property and a reference to it
function spi(): void { $r = &C::$i; $r += 10; var_dump(C::$i); C::$i = 7; var_dump($r); }
function spf(): void { $r = &C::$f; $r *= 2.0; var_dump(C::$f); C::$f = 7.5; var_dump($r); }
function spb(): void { $r = &C::$b; $r = false; var_dump(C::$b); C::$b = true; var_dump($r); }
function sps(): void { $r = &C::$s; $r .= "t"; var_dump(C::$s); C::$s = "u"; var_dump($r); }
function spa(): void { $r = &C::$a; $r[] = 2; var_dump(C::$a); C::$a = [9]; var_dump($r); }
function spo(): void { $r = &C::$o; $r = new P("sp"); var_dump(C::$o->n); C::$o = new P("sq"); var_dump($r->n); }
spi(); spf(); spb(); sps(); spa(); spo();

// a by-value parameter captured by reference, written in the closure
function vi(int $v): int { $c = function () use (&$v): void { $v++; }; $c(); return $v; }
function vf(float $v): float { $c = function () use (&$v): void { $v += 0.5; }; $c(); return $v; }
function vb(bool $v): bool { $c = function () use (&$v): void { $v = !$v; }; $c(); return $v; }
function vs(string $v): string { $c = function () use (&$v): void { $v .= "c"; }; $c(); return $v; }
/** @param int[] $v */
function va(array $v): int { $c = function () use (&$v): void { $v[] = 4; }; $c(); return array_sum($v); }
function vo(P $v): string { $c = function () use (&$v): void { $v = new P($v->n . "c"); }; $c(); return $v->n; }
var_dump(vi(1), vf(1.0), vb(true), vs("p"), va([1, 2]), vo(new P("p")));

// a local captured by reference
function locals(): void {
    $i = 1; $f = 2.5; $b = true; $s = "l"; $a = [1]; $o = new P("l");
    $c = function () use (&$i, &$f, &$b, &$s, &$a, &$o): void { $i *= 3; $f /= 2; $b = !$b; $s .= "m"; $a[] = 8; $o = new P("m"); };
    $c();
    var_dump($i, $f, $b, $s, $a, $o->n);
    unset($i, $s);
    $i = 5; $s = "n";
    $c();
    var_dump($i, $f, $b, $s, count($a));
}
locals();

// a function returning a local by reference
function &ri(): int { $v = 4; return $v; }
function &rf(): float { $v = 4.5; return $v; }
function &rb(): bool { $v = true; return $v; }
function &rs(): string { $v = "r" . strlen("abc"); return $v; }
/** @return int[] */
function &ra(): array { $v = [4, 5]; return $v; }
function &ro(): P { $v = new P("r"); return $v; }
function bound(): void {
    $i = &ri(); $i++; var_dump($i, ri());
    $f = &rf(); $f++; var_dump($f, rf());
    $b = &rb(); $b = !$b; var_dump($b, rb());
    $s = &rs(); $s .= "s"; var_dump($s, rs());
    $a = &ra(); $a[] = 6; var_dump(count($a), count(ra()));
    $o = &ro(); var_dump($o->n, ro()->n);
}
bound();

// a by-ref generator parameter: kept by the callee
function ki(int &$v): Generator { $v++; yield $v; $v++; yield $v; }
function kf(float &$v): Generator { $v += 0.5; yield $v; }
function kb(bool &$v): Generator { $v = !$v; yield $v; }
function ks(string &$v): Generator { $v .= "k"; yield $v; }
/** @param int[] $v */
function ka(array &$v): Generator { $v[] = 7; yield count($v); }
function ko(P &$v): Generator { $v = new P($v->n . "k"); yield $v->n; }
function gens(): void {
    $i = 1; $f = 1.0; $b = false; $s = "s"; $a = [1]; $o = new P("o");
    foreach (ki($i) as $x) { var_dump($x, $i); }
    foreach (kf($f) as $x) { var_dump($x, $f); }
    foreach (kb($b) as $x) { var_dump($x, $b); }
    foreach (ks($s) as $x) { var_dump($x, $s); }
    foreach (ka($a) as $x) { var_dump($x, count($a)); }
    foreach (ko($o) as $x) { var_dump($x, $o->n); }
}
gens();

// a temporary passed to a kept by-ref parameter (php: a Notice)
function temps(): void {
    foreach (ki(si()) as $x) { var_dump($x); }
    foreach (kf(sf()) as $x) { var_dump($x); }
    foreach (kb(sb()) as $x) { var_dump($x); }
    foreach (ks(ss()) as $x) { var_dump($x); }
    foreach (ka(mk()) as $x) { var_dump($x); }
    foreach (ko(mp()) as $x) { var_dump($x); }
}
/** @return int[] */
function mk(): array { return [1, 2, 3]; }
function mp(): P { return new P("t"); }
temps();

// an omitted default of a kept by-ref parameter
function di(int &$v = 3): Generator { $v++; yield $v; }
function df(float &$v = 3.5): Generator { $v++; yield $v; }
function db(bool &$v = true): Generator { $v = !$v; yield $v; }
function ds(string &$v = "d"): Generator { $v .= "e"; yield $v; }
foreach ([di(), df(), db(), ds()] as $g) {
    foreach ($g as $x) { var_dump($x); }
}

// the same value through an untyped holder
function bump(&$v): void { $v = $v . "1"; }
function hold(): void {
    $i = 2; $b = true; $s = "h"; $a = [1];
    $h = &$i; $h = 6; var_dump($i);
    $k = &$b; $k = false; var_dump($b);
    $l = &$s; bump($l); var_dump($s);
    $m = &$a; $m[] = 2; var_dump($a);
}
hold();

// a global bound to a typed property, then unbound
$bi = 5; $bb = true; $bs = "b";
function bind(Q $q): void {
    global $bi, $bb, $bs;
    $q->i = &$bi; $q->b = &$bb; $q->s = &$bs;
    $q->i = 8; $q->b = false; $q->s .= "c";
    var_dump($bi, $bb, $bs);
    try { $bi = "no"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    unset($q->i, $q->b, $q->s);
    $bi = 9; $bb = true; $bs = "z";
    var_dump($bi, $bb, $bs);
}
bind(new Q());
var_dump($bi, $bb, $bs);
