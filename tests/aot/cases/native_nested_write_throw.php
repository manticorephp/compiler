<?php
// @native
// A nested write that throws half way leaves every level it separated owned once.
function t(int $n): string {
    $a = json_decode('{"m":{"k":5},"j":"sss"}', true);
    $b = $a;
    try { $a['m']['k']['x'] = 1; } catch (Error $e) { }
    $fill = [];
    for ($i = 0; $i < 8; $i++) { $fill[] = ['f' => $n, 'g' => $i]; }
    $a['z'] = $n;
    $c = $b;
    $c['w'] = 1;
    unset($b);
    for ($i = 0; $i < 8; $i++) { $fill[] = ['h' => $n, 'i' => $i]; }
    return json_encode($a) . json_encode($c);
}
// the same before a typed reference's TypeError, whatever holds the array
class O { public ?int $n = null; }
class H { public $p; public static $s; }
function drop(array $a, array $b): string { $fill = []; for ($i = 0; $i < 8; $i++) { $fill[] = ['f' => $i, 'g' => $i]; } return json_encode($a) . json_encode($b) . "\n"; }
function loc(): void { $o = new O; $a = json_decode('{"k":1,"j":"sss"}', true); $a['k'] = &$o->n; $b = $a; try { $a['k'] = "s"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; } $a['z'] = 1; echo drop($a, $b); }
function prop(): void { $o = new O; $h = new H; $h->p = json_decode('{"k":1,"j":"sss"}', true); $h->p['k'] = &$o->n; $b = $h->p; try { $h->p['k'] = "s"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; } $h->p['z'] = 1; echo drop($h->p, $b); }
function stat_(): void { $o = new O; H::$s = json_decode('{"k":1,"j":"sss"}', true); H::$s['k'] = &$o->n; $b = H::$s; try { H::$s['k'] = "s"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; } H::$s['z'] = 1; echo drop(H::$s, $b); }
for ($n = 0; $n < 3; $n++) { loc(); prop(); stat_(); }
$want = [];
for ($n = 0; $n < 2000; $n++) { $s = t($n); if ($n % 500 === 0) { echo $s, "\n"; } }
