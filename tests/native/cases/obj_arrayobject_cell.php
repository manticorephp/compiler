<?php
// @nbe-openssl
// count / ArrayAccess / unset / foreach of an ArrayObject held in a cell (a `mixed` parameter), next to an array;
// a plain object in a cell walked by foreach; the incremental hash API (HashContext).
function f(mixed $x): void {
    echo count($x), " ", $x[1] ?? "-", " ", isset($x["k"]) ? "y" : "n", "\n";
    $x["k"] = 5;
    $x[] = 9;
    unset($x[0]);
    echo count($x), " ", $x["k"], "\n";
    foreach ($x as $k => $v) { echo $k, "=", $v, " "; }
    echo "\n";
}
f(new ArrayObject([1, 2, 3]));
f([1, 2, 3]);
$o = new ArrayObject(["a" => 1]);
echo count($o), "\n";
class P
{
    public int $a = 1;
    public string $b = "two";
}
function walk(mixed $o): void
{
    foreach ($o as $k => $v) {
        echo $k, "=", $v, " ";
    }
    echo "\n";
}
walk(new P());
walk(new ArrayObject(["x" => 1]));
$ctx = hash_init("sha256");
hash_update($ctx, "ab");
$copy = hash_copy($ctx);
hash_update($ctx, "c");
echo hash_final($ctx), "\n", hash_final($copy), "\n";
$h = hash_init("md5", HASH_HMAC, "key");
hash_update($h, "data");
echo hash_final($h), "\n";
