<?php
// A checked build compares what a string's header says of its bytes with the bytes: a write behind the runtime's back (poke) is caught.
// @nbe-check
$s = '';
for ($i = 0; $i < 40; $i++) { $s .= 'a'; }
var_dump(mb_check_encoding($s, 'UTF-8'), mb_strlen($s));
$s .= 'é';
var_dump(mb_check_encoding($s, 'UTF-8'), mb_strlen($s));
poke_i8(int_to_ptr(str_bytes($s)), 3, 0xFF);
var_dump(mb_check_encoding($s, 'UTF-8'));
