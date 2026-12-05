<?php
function s(string $k): bool { return in_array($k, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true); }
function i(int $k): bool { return in_array($k, [1, 5, 9], true); }
function m(mixed $k): bool { return in_array($k, ['a', 'b', 3, '7'], true); }
function one(mixed $k): bool { return in_array($k, ['x'], true); }
function loose(mixed $k): bool { return in_array($k, ['a', 3], false); }
$a = ['CONTENT_TYPE' => 1, 'CONTENT_LENGTH' => 2, 'X' => 3, 'CONTENT_MD5x' => 4, 'content_type' => 5, 7 => 6, '' => 7];
foreach ($a as $k => $v) { echo var_export($k, true), ' ', var_export(m($k), true), ' ', var_export(one($k), true), "\n"; }
foreach (['CONTENT_TYPE', 'CONTENT_MD5', 'CONTENT_', '', 'CONTENT_LENGTHS'] as $k) { echo $k, ' ', var_export(s($k), true), "\n"; }
foreach ([1, 5, 9, 0, 2, -1] as $k) { echo $k, ' ', var_export(i($k), true), "\n"; }
foreach ([null, true, 1.0, 3, '3', 'a', 'b', '7', 7, [], 'A'] as $k) { echo var_export(m($k), true), ' ', var_export(loose($k), true), "\n"; }
$n = 0;
foreach ($a as $k => $v) { if (in_array($k, ['X', 7], true)) { $n += $v; } }
echo $n, "\n";
class PB { public function __construct(protected array $parameters = []) {} }
class SB extends PB {
    public function hdr(): array {
        $h = [];
        foreach ($this->parameters as $key => $value) {
            if (\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) && '' !== $value) { $h[$key] = $value; }
        }
        return $h;
    }
}
print_r((new SB(['A' => 1, 'CONTENT_TYPE' => 'x', 'CONTENT_LENGTH' => '', 5 => 'y']))->hdr());
$env = getenv();
$m = 0; foreach ($env as $ek => $ev) { if (\in_array($ek, ['PATH', 'HOME'], true)) { $m++; } }
echo $m >= 1 ? "env ok\n" : "env none\n";
