<?php
// A #[RefOut] by-ref param hinted bare `array` types the caller's variable from its @param-out (or cell keys and elements), not `unknown`.
/** @param-out array<string,mixed> $result */
function fill(string $s, #[\Manticore\Attr\RefOut] array &$result = []): void
{
    $result = [];
    foreach (explode('&', $s) as $kv) {
        [$k, $v] = explode('=', $kv) + [1 => ''];
        $result[$k] = $v;
    }
}
function fill2(string $s, #[\Manticore\Attr\RefOut] array &$result): void
{
    $result = $s === '' ? [1, 2] : ['k' => $s, 3 => 4.5];
}
function s(string $q, string $k): string
{
    $params = [];
    if ($q !== '') { fill($q, $params); }
    if (isset($params[$k])) { return 'has ' . $k; }
    $params[$k] = 'v';
    return http_build_query($params);
}
echo s('b=2&a=1', 'a'), "\n", s('b=2', 'a'), "\n", s('', 'z'), "\n";
$out = [];
fill2('x', $out);
var_dump($out);
$out2 = ['z' => 0];
fill2('', $out2);
foreach ($out2 as $k => $v) { echo $k, '=', $v, "\n"; }
$q = [];
parse_str('x=1&y[]=2&y[]=3', $q);
echo isset($q['x']) ? 'x ' : '-', count($q['y']), "\n";
