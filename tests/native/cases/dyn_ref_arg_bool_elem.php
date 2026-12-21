<?php
// A bool element of a raw array as an argument of a spread (dynamic) call where some target takes it by reference: boxed as a bool and written back (Carbon callHumanDiffAlias).
class C {
    public function dfh($other = null, $syntax = null, $short = false, $parts = 1): string
    { return var_export([$other, $syntax, $short, $parts], true); }
    public function h(string $size, array $parameters): string
    {
        $sizes = ['short' => true, 'long' => false];
        return $this->dfh(null, 1, $sizes[$size], ...$parameters);
    }
}
function setter($a, $b, &$flag) { $flag = !$flag; return 'set'; }
$c = new C;
echo $c->h('short', [3]), "\n", $c->h('long', []), "\n";
$fn = 'setter';
$flags = ['x' => true];
echo $fn(1, 2, $flags['x']), "\n";
var_dump($flags);
$cb = [$c, 'dfh'];
echo $cb(1, 2, $flags['x']), "\n";
