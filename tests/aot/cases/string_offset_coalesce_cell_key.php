<?php
// `$s[$i] ?? null` / `?? 0` / `?? false` over a string offset whose key is a cell local or mixed (Request::create)
function f(string $uri): string {
    $o = '';
    if (($i = strcspn($uri, ':/?#')) && ':' === ($uri[$i] ?? null)) { $o .= 'scheme@' . $i; }
    if (false !== ($i = strpos($uri, '\\'))) { $o .= ' bs@' . $i; }
    $j = strcspn($uri, '?');
    var_dump($uri[$j] ?? null, $uri[100] ?? 'none');
    return $o;
}
var_dump(f('http://x'), f('a\\b?c'), f(''));
function g(string $s, mixed $k): void {
    $i = strpos($s, 'b');
    $a = $s[$i] ?? 0;
    $b = $s[$k] ?? false;
    var_dump($a, $b, isset($s[$k]), isset($s[$i]));
}
g('abc', 1); g('abc', '2'); g('xyz', 'q'); g('abc', 7);
