<?php
const MAPS = ['a' => [1 => 'ONE', 2 => 'TWO'], 'b' => [3 => 'THREE']];
function maps(): void {
    static $resolved;
    if (!$resolved) {
        foreach (MAPS as $k => $map) {
            foreach ($map as $v => $name) {
                if (defined($name)) {
                    $resolved[$k][constant($name)] = $name;
                } elseif (!isset($resolved[$k][$v])) {
                    $resolved[$k][$v] = $name;
                }
            }
        }
    }
    echo json_encode($resolved), "\n";
}
const TWO = 22;
maps(); maps();
function cnt(array $m): int { return count($m); }
function reads(): void {
    static $resolved;
    $resolved['a'][1] = 'x';
    $resolved['a'][2] = 'y';
    echo $resolved['a'][2], cnt($resolved['a']), "\n";
    $o = new ArrayObject([1]);
    try { echo $resolved['a'][1] + [1], "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
reads();
