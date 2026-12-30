<?php
// A throw between a by-reference argument and its call gives back what the call had taken for it
class V { function __destruct() { echo "d "; } }
class Q { public $s = "x"; public mixed $v = null; public string $t = "t"; function __destruct() { echo "d "; } }
function thrower(): int { throw new Exception("e"); }
function f(mixed &$x, int $n): void { $x = 1; }
function f2(mixed &$x, mixed &$y, int $n): void {}
function typed(string &$x, int $n): void {}
function obj(?V &$x, int $n): void {}
function after(string $s): void { echo $s, "after\n"; }
function one(): void { $o = new Q; try { f($o->s, thrower()); } catch (Exception $e) { echo "c "; } $o = null; after("one "); }
function two(): void { $o = new Q; try { f2($o->s, $o->s, thrower()); } catch (Exception $e) { echo "c "; } $o = null; after("two "); }
function three(): void { $o = new Q; $r = &$o->s; unset($r); try { typed($o->s, thrower()); } catch (Exception $e) { echo "c "; } $o = null; after("three "); }
function four(): void { $n = null; try { f($n->s, 1); } catch (Error $e) { echo "c "; } $o = new Q; try { f2($o->s, $n->s, 1); } catch (Error $e) { echo "c "; } $o = null; after("four "); }
function five(): void { $o = new Q; $o->v = new V; try { obj($o->v, thrower()); } catch (Exception $e) { echo "c "; } $o = null; after("five "); }
function six(): void { $v = new V; try { f($v, thrower()); } catch (Exception $e) { echo "c "; } $v = null; after("six "); }
function seven(): void { $o = new Q; $o->v = new V; $k = 'v'; try { f($o->$k, thrower()); } catch (Exception $e) { echo "c "; } $o = null; after("seven "); }
function eight(): void { $a = [new V]; try { f($a[0], thrower()); } catch (Exception $e) { echo "c "; } $a = null; after("eight "); }
function nine(): void { $o = new Q; try { f($o->s, strlen((string)thrower())); } finally { echo "f "; } }
one(); two(); three(); four(); five(); six(); seven(); eight();
try { nine(); } catch (Exception $e) { echo "c "; } after("nine ");
