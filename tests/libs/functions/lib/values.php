<?php
namespace Text;
function values_helper(array $x): string { return \implode('/', $x) . 'A'; }
function run(): string { return values_helper([1, 2]) . values_helper(['x']); }
function drop(mixed $v): int { $v = null; return 1; }
function keep(mixed $v): array { static $held = []; $held[] = $v; return $held; }
function swap(mixed &$a, mixed &$b): void { $t = $a; $a = $b; $b = $t; }
function bail(int $c): void { try { echo "in\n"; exit($c); } catch (\Throwable $e) { echo "never\n"; } finally { echo "nofin\n"; } }
function chain(): void { try { throw new \LogicException('one'); } finally { throw new \RuntimeException('two'); } }
/** @param array<string, int> $m */
function sorted(array $m): array { \arsort($m); return \array_slice($m, 0, 2, true); }
function eq(mixed $a, mixed $b): string { return ($a == $b ? 'eq' : 'ne') . ($a === $b ? 'ID' : '') . ($a <=> $b); }
function js(mixed $v): string { return \json_encode($v, \JSON_THROW_ON_ERROR); }
function nul(?string $s): string { return $s ?? 'null!'; }
function ov(int $a): int { return $a + \PHP_INT_MAX; }
function deflt(int $a = 3, array $o = ['k' => 1], ?float $f = null): string { return $a . \count($o) . \var_export($f, true); }
function pick(string $x): string { return match (true) { \str_starts_with($x, 'a') => 'A', default => throw new \UnexpectedValueException("bad $x") }; }
