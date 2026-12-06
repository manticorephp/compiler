<?php
// raw-memory builtins (superset, no php oracle: expected written by hand)
$p = \Runtime\Libc\malloc(16);
poke_i32($p, 0, -5);
poke_i16($p, 4, 65535);
poke_i8($p, 6, 200);
poke_f64($p, 8, 2.5);
echo peek_i32($p, 0), " ", peek_u32($p, 0), " ", peek_u16($p, 4), " ", peek_i16($p, 4), " ", peek_u8($p, 6), " ", peek_i8($p, 6), " ", peek_f64($p, 8), "\n";
$q = ptr_offset($p, 8);
echo peek_f64($q, 0), " ", ptr_to_int($q) - ptr_to_int($p), "\n";
poke_i64($p, 0, PHP_INT_MIN);
echo peek_i64($p, 0), "\n";
\Runtime\Libc\free($p);
