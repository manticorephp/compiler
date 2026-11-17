<?php
// An exception handler that throws: its exception is the uncaught one (the LLVM binary's fatal line, exit 255).
function h(Throwable $e): void { echo "h: ", $e->getMessage(), "\n"; throw new LogicException("from h"); }
set_exception_handler('h');
echo "before\n";
throw new RuntimeException("boom");
