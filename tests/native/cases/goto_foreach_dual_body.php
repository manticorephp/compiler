<?php
// A foreach over an erased subject lowers its body once per walk (iterator and array): a label inside it belongs to its copy.
class Bag implements IteratorAggregate {
    public function __construct(private array $a) {}
    public function getIterator(): Iterator { return new ArrayIterator($this->a); }
}
function walk($values, &$cnt, &$flag) {
    $out = [];
    foreach ($values as $k => $v) {
        $is = is_array($v);
        if ($is) {
            $v = count($v);
            goto done;
        } elseif (!is_object($v)) {
            goto done;
        }
        $cnt++;
        $v = 'obj';

        done:
        $out[$k] = $v;
        $flag = $flag && $v !== 'obj';
    }
    return $out;
}
$cnt = 0; $flag = true;
echo json_encode(walk([1, 'a' => [2, 3], 'z' => 's'], $cnt, $flag)), $cnt, $flag ? 'T' : 'F', "\n";
$cnt = 0; $flag = true;
echo json_encode(walk(new Bag([4, [5], new stdClass]), $cnt, $flag)), $cnt, $flag ? 'T' : 'F', "\n";
