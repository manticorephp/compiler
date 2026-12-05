<?php
// a string local into a `bool` parameter (HttpCache: `explode()`'s pieces into `handle(..., bool $ignoreErrors)`)
class Sur { public function handle(object $cache, string $uri, string $alt, bool $ignoreErrors): string { return $uri . '|' . $alt . '|' . var_export($ignoreErrors, true); } }
$s = new Sur;
foreach (["/a\n/b\n1\nrest", "/c\n\n0\nx", "/d\n/e\n\ny"] as $chunk) {
    [$uri, $alt, $ignoreErrors, $part] = explode("\n", $chunk, 4);
    echo $s->handle($s, $uri, $alt, $ignoreErrors), ' ', $part, "\n";
}
$f = 0.5;
echo $s->handle($s, 'f', 'g', $f), "\n";
