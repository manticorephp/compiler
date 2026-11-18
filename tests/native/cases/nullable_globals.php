<?php
// ?string boundaries (null passes as the null pointer) and $GLOBALS / `global` sharing one module cell
function f(?string $s): ?string { $s .= ""; echo "[" . $s . "]", strlen((string)$s), "\n"; return $s === "" ? null : $s; }
function g(mixed $m): void { var_dump(f($m)); }
g(null); g("x");
function maybe(?string $id): string { return $id === null ? "null" : "str:" . $id; }
$row = ['plain', 7, null];

echo maybe($row[0]), " ", maybe($row[2]), "\n";
$GLOBALS['gi'] = [0, 1];
$GLOBALS['gn'] = 5;
function rd(): int { global $gi, $gn; $x = $gi; return count($x) + $gn; }
echo rd(), "\n";
$list = [1, 2];
function cmp(): void { global $list; var_dump($GLOBALS["list"] === $list); }
cmp();
