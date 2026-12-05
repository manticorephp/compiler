<?php
abstract class N { public string $kind = ''; }
final class L extends N { public function __construct(public string $v) { $this->kind = 'lit'; } }
final class C extends N {
    /** @param N[] $args */
    public function __construct(public string $function, public array $args) { $this->kind = 'call'; }
}
final class M extends N {
    /** @param N[] $args */
    public function __construct(public string $method, public array $args) { $this->kind = 'mcall'; }
}
function scan(N $n): string {
    $fnName = '';
    $args = null;
    if ($n->kind === 'call') {
        /** @var C $n */
        $fnName = $n->function;
        $args = $n->args;
    } elseif ($n->kind === 'mcall') {
        /** @var M $n */
        $fnName = $n->method;
        $args = $n->args;
    }
    $out = $fnName . ':';
    if ($args !== null) {
        /** @var N[] $argl */
        $argl = $args;
        foreach ($argl as $a) { $out .= $a->kind . ','; }
    }
    return $out . "\n";
}
echo scan(new C('f', [new L('x'), new L('y')])), scan(new M('m', [])), scan(new L('z'));
