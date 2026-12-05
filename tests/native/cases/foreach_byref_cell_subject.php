<?php
// By-ref foreach over a `mixed` (cell) subject: an owned local is written in place, a borrowed param walks a copy,
// null or a scalar raises php's warning text as a TypeError; elements of erased arrays by reference.
function owned(mixed $seed): mixed {
    $v = $seed;
    $v = is_array($v) ? $v : $v;
    foreach ($v as $k => &$x) { $x = is_int($x) ? $x * 10 : $k; }
    unset($x);
    return $v;
}
function count_ref(mixed $v): int { $n = 0; foreach ($v as &$x) { $n++; } return $n; }
var_dump(owned([1, 2, 'a' => 'z']));
try { var_dump(owned(null)); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$keep = [5, 6];
echo count_ref($keep), ' ', json_encode($keep), "\n";
try { owned("str"); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
function inc(int &$n): void { $n++; }
$m = [1];
inc($m[0]); echo json_encode($m), "\n";
try { inc($m[3]); } catch (TypeError $e) { echo "TypeError\n"; }

function w(array &$c): void { $c['on'] = true; }
$d = json_decode('{"a":{"b":{"c":1}}}', true);
w($d['a']['b']);
w($d['a']);
echo json_encode($d), "\n";
final class R { private array $n = []; function add(string $k, int $v): void { $this->n[$k] ??= []; array_unshift($this->n[$k], $v); } function get(): array { return $this->n; } }
$r = new R; $r->add('x', 1); $r->add('x', 2);
echo json_encode($r->get()), "\n";
