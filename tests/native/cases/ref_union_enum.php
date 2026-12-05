<?php
// Union- and enum-typed property references: php's union coercion (int, float, string, bool order), several typed holders, enum arms.
enum Suit { case Hearts; case Spades; }
class A { public int|string $u = 1; public ?Suit $s = null; public int|float $n = 0; public string|bool $sb = ''; }
class B { public int|float $n = 0; public int $i = 0; public float $f = 0.0; }
$a = new A;
$r = &$a->u;
$r = "x"; var_dump($a->u);
$r = 5; var_dump($a->u);
$r = 2.0; var_dump($a->u);
try { $r = 2.5; var_dump($a->u); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$r = true; var_dump($a->u);
try { $r = [1]; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump($a->u);
$s = &$a->s;
$s = Suit::Spades; var_dump($a->s);
$s = null; var_dump($a->s);
try { $s = 3; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$n = &$a->n;
$n = "7"; var_dump($a->n);
$n = "7.5"; var_dump($a->n);
$n = "1e2"; var_dump($a->n);
try { $n = "abc"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$b = new B;
$m = &$b->n;
$a->n = &$m;
$m = 3; var_dump($a->n, $b->n);
$q = &$b->i;
try { $b->f = &$q; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $q = "5"; var_dump($b->i, $b->f); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$p = &$a->sb;
$p = 5; var_dump($a->sb);
$p = false; var_dump($a->sb);
function setU(&$x) { $x = "via"; }
setU($a->u); var_dump($a->u);
try { setU($a->s); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
