<?php

// class_parents / class_implements answer the same on every call, and a caller's write to the result stays its own.

interface I1 {}
interface I2 extends I1 {}
class A implements I2 {}
class B extends A {}
class C extends B {}

for ($i = 0; $i < 3; $i++) {
    foreach ([new C(), 'B', 'A', 'I2'] as $subject) {
        $p = class_parents($subject);
        $n = class_implements($subject);
        if ($n !== false) {
            ksort($n);
        }
        echo json_encode($p), ' ', json_encode($n), "\n";
        if ($p !== false) {
            $p['mine'] = 'x';
        }
    }
}
