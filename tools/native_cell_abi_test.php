<?php
// Zend-hosted cross-check of the cell header constants (docs/design/native/cells.md step 0):
//   php -d xdebug.mode=off tools/native_cell_abi_test.php
require __DIR__ . '/../src/Compile/MemoryAbi.php';
use Compile\MemoryAbi as A;
$ok = A::cellHeader(A::CELL_TAG_NULL) === A::CELL_NULL
    && A::cellHeader(A::CELL_TAG_ARRAY) === A::CELL_ARRAY_TAG_BITS
    && A::cellHeader(A::CELL_TAG_REF) === A::CELL_REF_TAG_BITS
    && A::cellHeader(A::CELL_TAG_INT) === (A::CELL_TAGGED_MIN | (A::CELL_TAG_INT << A::CELL_TAG_SHIFT));
echo $ok ? "PASS\n" : "FAIL\n";
exit($ok ? 0 : 1);
