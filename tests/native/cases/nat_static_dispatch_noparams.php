<?php
// A static method with no parameters called through an instance, implementers returning different arrays.
interface ESub { public static function sevents(): array; }
class S1 implements ESub { public static function sevents(): array { return ['r' => [['onR', 256]]]; } }
class S2 implements ESub { public static function sevents(): array { return ['x' => ['onX', -255]]; } }
function show(ESub $s): void {
    foreach ($s->sevents() as $ev => $params) {
        echo $ev, ' ', is_string($params[0]) ? 'str' : 'arr', "\n";
    }
}
show(new S1());
show(new S2());
