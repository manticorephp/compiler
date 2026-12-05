<?php
// get_declared_classes() answers from one memoized list: a caller that edits its copy leaves the next call's list alone.
class MyZeta {}
class MyAlpha {}
class MyMid {}
class MyBeta extends MyAlpha {}
interface MyIface {}
trait MyTrait {}

function mine(array $all): array {
    $out = [];
    foreach ($all as $n) { if (\str_starts_with($n, "My")) { $out[] = $n; } }
    \sort($out);
    return $out;
}

$a = get_declared_classes();
$a[] = 'MyInjected';
$a[0] = 'MyFirst';
\array_pop($a);
echo \implode(',', mine($a)), "\n";
for ($i = 0; $i < 5; $i++) {
    $b = get_declared_classes();
    echo \implode(',', mine($b)), "\n";
}
echo \implode(',', mine(get_declared_interfaces())), "\n";
echo \implode(',', mine(get_declared_traits())), "\n";
