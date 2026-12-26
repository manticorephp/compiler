<?php
// a builtin's fresh array as a conditional arm beside a literal is released once
function parse(string $cb): array { return str_contains($cb, '@') ? explode('@', $cb, 2) : [$cb, null]; }
function pick(string $cb, bool $b): array { return $b ? [$cb] : explode(',', $cb); }
function run(string $name, Closure $f): void {
    for ($i = 0; $i < 2000; $i++) { $f($i); }
    $a = memory_get_peak_usage();
    for ($i = 0; $i < 200000; $i++) { $f($i); }
    echo $name, memory_get_peak_usage() - $a < 4000000 ? " flat\n" : " grew\n";
}
[$c, $m] = parse('App\\Ctl@index');
echo $c, ' ', $m, ' ', json_encode(parse('x')), ' ', json_encode(pick('a,b', false)), "\n";
run('parse', function (int $i): void { $r = parse("App\\C$i@index"); });
run('pick', function (int $i): void { $r = pick("a$i,b,c", $i % 2 === 0); });
