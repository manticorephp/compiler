<?php
// A by-ref array param the callee reassigns holds the buffer the store built (cells for a bare `array &`): every later mutator writes that representation.
final class N { public function __construct(public int $v) {} }
enum E { case A; case B; }
function unshiftInt(array &$a): void { $a = [1]; \array_unshift($a, 2, 3); }
function unshiftStr(array &$a): void { $a = ['x']; \array_unshift($a, 'y'); }
function unshiftFloat(array &$a): void { $a = [1.5]; \array_unshift($a, 2.5); }
function pushInt(array &$a): void { $a = [1]; \array_push($a, 2); $a[] = 3; }
function setObj(array &$a): void { $a = [new N(1)]; $a[0] = new N(99); $a[] = new N(7); }
function setInt(array &$a): void { $a = [1, 2]; $a[1] = 20; }
function spliceObj(array &$a): void { $a = [new N(1)]; \array_splice($a, 0, 0, [new N(99)]); }
function assocInt(array &$a): void { $a = ['k' => 1]; $a['j'] = 2; }
function fromLocal(array &$a): void { $l = [4, 5]; $a = $l; \array_unshift($a, 3); }
function popShift(array &$a): void { $a = [new N(1), new N(2), new N(3)]; \array_pop($a); \array_shift($a); \array_unshift($a, new N(0)); }
function enumList(array &$a): void { $a = [E::A]; \array_unshift($a, E::B); }
function assocObj(array &$a): void { $a = ['k' => new N(1)]; $a['j'] = new N(2); }
function show(string $tag, array $a): void {
    echo $tag, ':';
    foreach ($a as $k => $x) { echo ' ', $k, '=', $x instanceof E ? $x->name : (\is_object($x) ? 'N' . $x->v : \var_export($x, true)); }
    echo "\n";
}
$a = []; unshiftInt($a); show('unshiftInt', $a); var_dump($a);
$a = []; unshiftStr($a); show('unshiftStr', $a);
$a = []; unshiftFloat($a); show('unshiftFloat', $a);
$a = []; pushInt($a); show('pushInt', $a);
$a = []; setObj($a); show('setObj', $a);
$a = []; setInt($a); show('setInt', $a);
$a = []; spliceObj($a); show('spliceObj', $a);
$a = []; assocInt($a); show('assocInt', $a);
$a = []; fromLocal($a); show('fromLocal', $a);
$a = []; popShift($a); show('popShift', $a); var_dump($a);
$a = []; enumList($a); show('enumList', $a);
$a = []; assocObj($a); show('assocObj', $a);
