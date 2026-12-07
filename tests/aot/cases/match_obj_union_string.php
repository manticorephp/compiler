<?php
interface DE {}
final class CT implements DE {}
final class CD implements DE {}
final class CC implements DE {}
function p(string $d): string|DE|null {
    if ($d === 'NULL') { return null; }
    return match ($d) {
        'ct()' => new CT(),
        'cd()' => new CD(),
        'cc()' => new CC(),
        default => $d,
    };
}
foreach (['NULL', 'ct()', 'cd()', 'zz'] as $x) { $r = p($x); echo is_object($r) ? get_class($r) : var_export($r, true), "\n"; }
