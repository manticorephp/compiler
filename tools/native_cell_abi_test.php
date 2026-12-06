<?php
// Zend-hosted cross-check of the cell header constants and the numeric-cell atom
// sets (docs/design/native/cells.md step 0, Atoms):
//   php -d xdebug.mode=off tools/native_cell_abi_test.php
require __DIR__ . '/../src/Compile/MemoryAbi.php';
require __DIR__ . '/../src/Compile/Mir/Type.php';
use Compile\MemoryAbi as A;
use Compile\Mir\Type as T;
$ok = A::cellHeader(A::CELL_TAG_NULL) === A::CELL_NULL
    && A::cellHeader(A::CELL_TAG_ARRAY) === A::CELL_ARRAY_TAG_BITS
    && A::cellHeader(A::CELL_TAG_REF) === A::CELL_REF_TAG_BITS
    && A::cellHeader(A::CELL_TAG_INT) === (A::CELL_TAGGED_MIN | (A::CELL_TAG_INT << A::CELL_TAG_SHIFT));
$ni = T::numericCell(T::NUM_INT | T::NUM_NULL);
$nf = T::numericCell(T::NUM_INT | T::NUM_FLOAT);
$ok = $ok && T::numericCell() === T::numericCell(T::NUM_ANY)
    && $ni === T::numericCell(T::NUM_INT | T::NUM_NULL)
    && $ni->isNumericCell() && $ni->toString() === T::numericCell()->toString()
    && $ni->unionWith($nf)->numericAtoms === (T::NUM_INT | T::NUM_FLOAT | T::NUM_NULL)
    && $nf->unionWith(T::cell())->numericAtoms === T::NUM_ANY
    && !$nf->numericMay(T::NUM_NULL | T::NUM_BOOL) && $ni->numericMay(T::NUM_NULL)
    && T::arithAtoms($ni, T::int_()) === (T::NUM_INT | T::NUM_FLOAT)
    && T::arithAtoms(T::numericCell(), T::int_()) === T::NUM_ANY
    && $ni->exactString() !== T::numericCell()->exactString();
echo $ok ? "PASS\n" : "FAIL\n";
exit($ok ? 0 : 1);
