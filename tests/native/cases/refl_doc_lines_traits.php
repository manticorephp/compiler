<?php
// @nbe-openssl
// Reflection's per-class doc table (trait names, start/end lines, doc comments) decodes natively
trait T1 { public function hi() { return 'hi'; } }
/** The class. */
abstract class K
{
    use T1;

    /** One. */
    public function one(): int
    {
        return 1;
    }

    abstract protected function abs(): void;
}
$r = new ReflectionClass('K');
echo implode(',', $r->getTraitNames()), ' ', $r->getStartLine(), ' ', var_export($r->getDocComment(), true), "\n";
foreach (['one', 'abs'] as $m) {
    $rm = new ReflectionMethod('K', $m);
    echo $m, ' ', $rm->getStartLine(), '-', $rm->getEndLine(), ' ', var_export($rm->getDocComment(), true), "\n";
}
var_dump(unserialize(serialize(['a' => [1, 2.5, true, null, "x;y"]])), unserialize('i:+5;'), get_class(unserialize('a:1:{i:0;O:8:"stdClass":0:{}}')[0]));
