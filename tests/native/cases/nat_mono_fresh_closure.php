<?php
// @nbe-openssl
// A clone of a generic that freshens its closures must not keep calls a previous Monomorphize round keyed
// by the generic's closure: asort with flags (uasort over a fresh closure) next to a cell-callback uasort.
$data = ['b' => 'img12', 'a' => 'IMG10', 'd' => 'img2', 'c' => 'img1'];
foreach ([ArrayObject::class, ArrayIterator::class] as $cls) {
    $o = new $cls($data);
    $o->asort(SORT_STRING | SORT_FLAG_CASE);
    echo implode(',', $o->getArrayCopy()), "\n";
    $o = new $cls($data);
    $o->uasort(fn(string $x, string $y): int => strlen($x) <=> strlen($y) ?: strcmp($x, $y));
    echo implode(',', $o->getArrayCopy()), "\n";
}
