<?php
// stdlib string functions called with strings keep their parameters `string` (no per-call null test or box
// inside the stdlib body); null from a user call site is still the project's TypeError (hand-written expected).
function probe(?string $a, ?string $b): void
{
    try { echo str_starts_with($a, $b) ? "T" : "F", "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo str_ends_with($a, $b) ? "T" : "F", "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo var_export(strpos($a, $b), true), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo strcmp($a, $b) <=> 0, "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo str_contains($a, $b) ? "T" : "F", "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
function via(mixed $a, mixed $b): void { probe($a, $b); }
via("hello world", "hello");
via("hello world", "world");
via("hello", "hello world");
via("", "");
via("abc", "");
via("abc", "abd");
via(null, "x");
via("x", null);
