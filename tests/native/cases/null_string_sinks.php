<?php
// null reaching a non-nullable scalar parameter: a TypeError in php 9's (and php's user-function) wording, for
// internal functions too, where php 8 only deprecates (project rule; superset: expected written by hand).
// A ?string still reads as null where null is allowed. (No var_dump: a catch makes objects possible, and the
// printers' object arms are M4.)
function probe(?string $s): void
{
    try { echo strtoupper($s), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo strtolower($s), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo substr($s, 0, 1), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo str_repeat($s, 2), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo strlen($s), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo ord($s), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo trim($s), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo str_pad($s, 3, "*"), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo ucfirst($s), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo strrev($s), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo count(explode(",", $s)), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo str_contains($s, "a") ? "true" : "false", "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo round(\intval($s)), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    echo sprintf("<%s>", $s), "[" . $s . "]", $s === null ? "true" : "false", $s === "" ? "true" : "false", $s ?? "dflt", "\n";
    echo $s === null ? "NULL" : "string(" . strlen($s) . ") \"" . $s . "\"", "\n";
}
function via(mixed $m): void { probe($m); }
via(null);
via("ab");
function num(mixed $m): void
{
    try { echo round($m), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
num(null);
num(2.5);
