<?php
final class P { public string $a = ''; public int $n = 0; public ?P $o = null; public array $l = []; }
function val(string $s): string { echo "eval $s\n"; return $s . '!'; }
function obj(): P { echo "eval obj\n"; return new P(); }
function lst(): array { echo "eval lst\n"; return [1, 2]; }
$p = new P();
$k = 'a';
$p->$k = val('x');
echo $p->a, "\n";
$k = 'o';
$p->$k = obj();
echo get_class($p->o), "\n";
$k = 'l';
$p->$k = lst();
echo count($p->l), "\n";
foreach ([null, 5, 'str'] as $bad) {
    try {
        $bad->$k = val('y');
    } catch (\Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    try {
        $bad->l = val('z');
    } catch (\Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
function maybe(bool $b): ?P { return $b ? new P() : null; }
$q = maybe(false);
try {
    $q->$k = val('w');
} catch (\Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
$q = maybe(true);
$k = 'n';
$q->$k = strlen(val('v'));
echo $q->n, "\n";
