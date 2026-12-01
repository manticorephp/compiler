<?php
// a ternary of a typed record array and a cell-element union (`$f ? $p : $p + $a`, DateCaster) joins to cell elements
final class Stub { public function __construct(public string $v, public string $attr = '') {} }
final class Caster {

    public static function castPeriod(array $a, int $filter): array
    {
        $p = ["~period" => new Stub('every day', "1\n2")];
        return $filter & 2 ? $p : $p + $a;
    }
}
echo json_encode(array_keys(Caster::castPeriod(['x' => new Stub('q')], 2))), json_encode(array_keys(Caster::castPeriod(['x' => new Stub('q')], 0))), "\n";
