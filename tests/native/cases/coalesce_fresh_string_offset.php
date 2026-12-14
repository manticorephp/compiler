<?php
class H { public function getHeader(string $n): string { return '7x'; } public function sz(): int { return 4; } }
function f(H $h, $x) {
  $size = $h->getHeader('c')[0] ?? -1;
  var_dump($size);
  if (0 > $size && 0 < $size = $h->sz() ?? -1) { var_dump($size); }
  $s2 = $h->getHeader('c')[$x] ?? -1;
  var_dump($s2);
}
f(new H, 1); f(new H, 9);
