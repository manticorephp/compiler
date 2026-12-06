<?php
// strcspn() with an explicit null $length answers 0 on the LLVM backend instead of scanning to the end
$l = null;
echo strcspn("hello world", "w", 0, $l), "\n";
echo strcspn("hello world", "w", 0, null), "\n";
echo strspn("aaab", "a", 0, null), "\n";
