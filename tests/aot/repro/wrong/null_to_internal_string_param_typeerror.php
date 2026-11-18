<?php
// null passed to a non-nullable scalar parameter of an internal function coerces instead of throwing TypeError (project rule: php 9 wording)
// issue: #751
function probe(?string $s, mixed $n): void
{
    try { echo strtoupper($s), "|\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo trim($s), "|\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo str_repeat("a", $n), "|\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { echo round($n), "|\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
probe(null, null);
