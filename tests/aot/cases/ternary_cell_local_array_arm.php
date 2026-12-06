<?php
// a ternary whose arm is a `null|array` local where an array is expected, after isset() of its element (ErrorHandler)
class Ctx { public function __construct(public int $type, public array $trace = []) {} }
function mk(int $type, bool $traced): ?Ctx {
    $lightTrace = null;
    if ($type > 0) {
        $lightTrace = $traced ? [['f' => 'a'], ['f' => 'b']] : [];
        return new Ctx($type, isset($lightTrace[1]) ? $lightTrace : []);
    }
    return $lightTrace === null ? null : new Ctx(0);
}
var_dump(mk(1, true)->trace, mk(2, false)->trace, mk(0, false));
