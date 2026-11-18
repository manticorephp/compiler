<?php
// mandel 800×600, 1000 iterations max: float loop.
function mandel(int $w, int $h): int {
  $c = 0;
  for ($y = 0; $y < $h; $y++) { for ($x = 0; $x < $w; $x++) {
    $cr = 3.0 * $x / $w - 2.0; $ci = 2.0 * $y / $h - 1.0; $zr = 0.0; $zi = 0.0; $k = 0;
    while ($k < 1000 && $zr * $zr + $zi * $zi < 4.0) { $t = $zr * $zr - $zi * $zi + $cr; $zi = 2.0 * $zr * $zi + $ci; $zr = $t; $k++; }
    $c += $k; } }
  return $c;
}
echo mandel(800, 600), "\n";
