<?php
$w = ['d','q','Y-m-d','abcdefgh','abcdefghi','exactly16bytes!!','seventeen bytes!!','','x'];
$n = 0;
for ($i = 0; $i < 900; $i++) { $c = $w[$i % 9]; if ($c === 'd' || $c === 'j' || $c === 'm' || $c === 'n' || $c === 'Y' || $c === 'y' || $c === 'H' || $c === 'G') $n++; }
echo $n, "\n";
foreach ($w as $a) foreach ($w as $b) { $x = $a . ''; echo $x === $b ? 1 : 0; }
echo "\n";
foreach ($w as $a) { $x = $a . ''; echo (int)($x === 'd'), (int)($x === 'Y-m-d'), (int)($x === 'abcdefgh'), (int)($x === 'abcdefghi'), (int)($x === 'exactly16bytes!!'), (int)($x === 'exactly16bytes!?'), (int)($x === 'seventeen bytes!!'), (int)($x === ''), (int)($x === 'abcdefgz'), ' '; }
echo "\n";
