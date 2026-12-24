<?php
// LLVM: a direct substr_count() with an empty needle and explode() with an empty separator return instead of throwing
// issue: #1096
$h = str_repeat("a", 3);
$e = str_repeat("a", 0);
try { echo substr_count($h, $e), "\n"; } catch (ValueError $x) { echo $x->getMessage(), "\n"; }
try { echo count(explode($e, $h)), "\n"; } catch (ValueError $x) { echo $x->getMessage(), "\n"; }
