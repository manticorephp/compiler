<?php
// `@$s[$i]` past the end answers "" (php's warning silenced); unsilenced it raises
function t(string $c): int { $x = @$c[3]; return strlen($x); }
var_dump(t(''), t('abcd'));
try { $s = 'ab'; echo $s[5]; } catch (\OutOfBoundsException $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
