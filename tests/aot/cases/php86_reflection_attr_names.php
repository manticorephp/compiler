<?php
// PHP 8.6: ReflectionAttribute namespace helpers.
namespace A\B {
    #[\Attribute] class Tag {}
    #[Tag] class Tagged {}
}
namespace {
    #[Attribute] class Top {}
    class C { #[Top] public function m() {} }
    foreach ([new ReflectionClass('A\B\Tagged'), new ReflectionMethod('C', 'm')] as $r) {
        $a = $r->getAttributes()[0];
        var_dump($a->getName(), $a->inNamespace(), $a->getNamespaceName(), $a->getShortName());
    }
}
