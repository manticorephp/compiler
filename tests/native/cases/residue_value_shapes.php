<?php
// Value shapes the HTTP / async preludes reach: enum methods on a nullable enum, $o::class, a void call as a value,
// a cell into an int list, `?array` returning null, `$p ?? new C`, a cell string index, `$n === false` on an int,
// one local bound by loops over differently typed elements and arrays
enum M: string {
    case G = 'GET';
    case P = 'POST';
    public function allows(): bool { return $this === M::P; }
}
function allows(string $s): bool { $m = M::tryFrom($s); return $m !== null && $m->allows(); }
var_dump(allows('GET'), allows('POST'), allows('X'));
function cls(mixed $m): string { return is_object($m) ? $m::class : '-'; }
echo cls(new ArrayObject()), ' ', cls(M::G), ' ', cls(3), "\n";
final class Box { public array $ids = []; public ?Box $next = null; public function close(): void { echo "closed\n"; } }
$b = new Box();
$f = fn() => $b->close();
var_dump($f());
foreach (json_decode('[1, "2", 3]') as $n) { $b->ids[] = $n; }
var_dump($b->ids);
function range2(string $s): ?array { return $s === '' ? null : [1, 2]; }
var_dump(range2('x'), count(range2('') ?? []));
$x = $b->next ?? new Box();
echo get_class($x), ' ', count($x->ids), "\n";
function firstAfter(string $h): string { $e = strpos($h, ':'); if ($e === false) { $e = -1; } $p = $e + 1; return $h[$p]; }
echo firstAfter('ab:cd'), firstAfter('zq'), "\n";
function w(int $n): string { return $n === false ? 'f' : 'n' . $n; }
echo w(3), "\n";
function g1(): Generator { yield 1; yield 2; }
function g2(): Generator { yield 'a'; }
foreach (g1() as $v) { echo $v; }
foreach (g2() as $v) { echo $v; }
echo "\n";
function walk(array &$node, int $d): void { if ($d === 0) { $node[] = 'leaf'; return; } $child = $node[0] ?? []; walk($child, $d - 1); $node[0] = $child; }
$tree = [];
walk($tree, 2);
echo json_encode($tree), "\n";
