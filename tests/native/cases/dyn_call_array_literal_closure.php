<?php
// An array-literal string reaching a closure's parameter that the closure calls is thunked
$fs = ['strrev', 'ucfirst'];
echo implode(' ', array_map(fn($f) => $f('ab'), $fs)), "\n";
$g = function (array $list): string { $o = ''; foreach ($list as $f) { $o .= $f('xy'); } return $o; };
echo $g(['strtoupper']), "\n";
