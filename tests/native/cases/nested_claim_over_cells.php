<?php
// @nbe-openssl
// `@return array<string, string[]>` over a body whose nested lists hold cells: the caller must read the elements as cells
/** @param string[] $names
 *  @return array<string, string[]> */
function slots(array $names): array {
    $out = [];
    foreach ($names as $s) {
        $dn = 'k' . \strlen($s);
        $out[$dn] = \array_merge([$s], $out[$dn] ?? []);
    }
    return $out;
}
/** @param int[] $ns
 *  @return array<string, array<string, int[]>> */
function deep(array $ns): array {
    $out = [];
    foreach ($ns as $n) {
        $k = 'n' . ($n % 2);
        $in = [];
        $in['x'] = \array_merge($out[$k]['x'] ?? [], [$n]);
        $out[$k] = $in;
    }
    return $out;
}
abstract class Base {
    /** @return array<string, string[]> */
    abstract public function rows(string $s): array;
    public function show(string $s): void {
        foreach ($this->rows($s) as $k => $l) {
            foreach (\array_reverse($l) as $x) { echo $k, ':', \strtoupper($x), "\n"; }
        }
    }
}
class Plain extends Base {
    public function rows(string $s): array { return ['p' => [$s, $s . '2']]; }
}
class Merged extends Base {
    /** @return array<string, string[]> */
    public function rows(string $s): array {
        $out = [];
        foreach (['a', 'b'] as $c) { $out['m'] = \array_merge($out['m'] ?? [], [$c . $s]); }
        return $out;
    }
}
/** @param array<string, string[]> $m */
function take(array $m): void {
    foreach ($m as $k => $l) { foreach (\array_reverse($l) as $x) { echo $k, '=', $x, "\n"; } }
}
class Holder {
    /** @var array<string, string[]> */
    public array $m = [];
    public function add(string $s): void { $this->m['h'] = \array_merge($this->m['h'] ?? [], [$s]); }
    /** @param string[] $names */
    public function set(array $names): void { $this->m = slots($names); }
}
foreach (slots(['ab' . $argc, 'cd' . $argc, 'xyz' . $argc]) as $dn => $ss) {
    foreach (\array_reverse($ss) as $s) { echo $dn, ' ', $s, "\n"; }
}
foreach (deep([$argc, 2, 3, 4]) as $k => $in) {
    foreach ($in as $x => $l) { $t = 0; foreach (\array_reverse($l) as $n) { echo $k, $x, $n, "\n"; $t += $n; } echo $t, "\n"; }
}
foreach ([new Plain(), new Merged()] as $o) { $o->show('q' . $argc); }
take(slots(['ab' . $argc, 'cd' . $argc]));
$h = new Holder();
$h->add('u' . $argc); $h->add('v' . $argc);
take($h->m);
$h->set(['ab' . $argc, 'cd' . $argc]);
take($h->m);
foreach ($h->m as $k => $w) { echo $k, ":", \is_array($w) ? \implode(",", $w) : $w, " "; }
echo "\n";
class S {
    /** @var array<string, string[]> */
    public static array $m = ['z' => ['zz']];
    /** @var array<string, string[]> */
    public array $p = ['y' => ['yy']];
    /** @var array<string, array<string, string[]>> */
    public array $q = [];
}
/** @param array<string, string[]> $m */
function byref(array &$m): void { foreach ($m as $k => $l) { foreach (\array_reverse($l) as $x) { echo $k, '&', $x, "\n"; } } $m['n'] = ['new']; }
function show(array $m): void { foreach ($m as $k => $l) { echo $k, ' ', \implode(',', \array_reverse($l)), "\n"; } }
$in = ['ab' . $argc, 'cd' . $argc];
S::$m = slots($in);
foreach (S::$m as $k => $l) { foreach (\array_reverse($l) as $x) { echo $k, $x, "\n"; } }
/** @var array<string, string[]> $loc */
$loc = slots($in);
foreach ($loc as $k => $l) { foreach (\array_reverse($l) as $x) { echo $k, $x, "\n"; } }
$c = $argc > 0 ? slots($in) : S::$m;
foreach ($c as $k => $l) { foreach (\array_reverse($l) as $x) { echo $k, $x, "\n"; } }
$f = /** @return array<string, string[]> */ fn(array $n): array => slots($n);
foreach ($f($in) as $k => $l) { foreach (\array_reverse($l) as $x) { echo $k, $x, "\n"; } }
$o = new S();
$o->p = slots($in);
foreach ($o->p as $k => $l) { foreach (\array_reverse($l) as $x) { echo $k, $x, "\n"; } }
$o->q['a'] = slots($in);
foreach ($o->q as $a => $m) { foreach ($m as $k => $l) { foreach (\array_reverse($l) as $x) { echo $a, $k, $x, "\n"; } } }
$r = slots($in);
byref($r);
show($r);
$m0 = 0;
for ($i = 0; $i < 60000; $i++) { $o->p = slots($in); S::$m = slots($in); $o->q['a'] = slots($in); if ($i === 20000) { $m0 = \memory_get_usage(); } }
echo \memory_get_usage() - $m0 < 1000000 ? 'flat' : 'grows', "\n";
