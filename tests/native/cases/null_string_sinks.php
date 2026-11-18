<?php
// A ?string holding null reaching string builtins / stdlib bodies: php coerces null to "" (with a deprecation),
// as the LLVM path does; it must never reach a helper as an unreadable pointer.
function sinks(?string $s): void
{
    echo "[", strtoupper($s), "|", strtolower($s), "|", substr($s, 0, 2), "|", str_repeat($s, 2), "|", trim($s), "|",
        strlen($s), "|", str_pad($s, 3, "*"), "|", ucfirst($s), "|", str_replace("a", "b", $s), "|",
        var_export(strpos($s . "x", "x"), true), "|", count(explode(",", $s)), "|", sprintf("<%s>", $s), "|",
        $s . "!", "|", str_contains($s, "") ? "y" : "n", "|", strrev($s), "|", ord($s), "]\n";
    $t = $s;
    $t .= "+";
    echo $t, " ", var_export($s === null, true), " ", var_export($s === "", true), " ", var_export($s == "", true), "\n";
    var_dump($s);
}
function via(mixed $m): void { sinks($m); }
via(null);
via("ab,c");
function late(bool $set): string { if ($set) { $v = "set"; } return strtoupper($v ?? "") . "."; }
echo late(true), late(false), "\n";
