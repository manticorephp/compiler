<?php
// Runtime\Unsafe is the stdlib's own surface: refused outside src/Runtime and prelude.
use function Runtime\Unsafe\addr;

echo \Runtime\Unsafe\load_u8(\Runtime\Unsafe\addr("x"), 0), "\n";
