<?php
// Nested array_merge result passed to an int[] constructor param reads back as NaN-boxed cell words
// issue: #724
final class Op
{
    /** @param int[] $srcs */
    public function __construct(public readonly array $srcs)
    {
    }
}

function wrap(array $args): Op
{
    return new Op($args);
}

wrap([4]);
$srcs = (new Op(\array_merge([1], \array_merge([2], [3]))))->srcs;
foreach ($srcs as $s) {
    echo $s + 1, "\n";
}
