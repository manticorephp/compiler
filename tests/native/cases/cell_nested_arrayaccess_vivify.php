<?php
// a nested write / isset through a cell base while some class implements ArrayAccess: a missing level is created (write) or answers false (isset), never "Undefined array key"
final class Bag implements ArrayAccess {
    private array $d = [];
    public function offsetExists(mixed $o): bool { echo "exists $o\n"; return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { echo "get $o\n"; return $this->d[$o] ?? null; }
    public function offsetSet(mixed $o, mixed $v): void { echo "set ", $o ?? 'null', "\n"; if ($o === null) { $this->d[] = $v; } else { $this->d[$o] = $v; } }
    public function offsetUnset(mixed $o): void { echo "unset $o\n"; unset($this->d[$o]); }
}
function mk(int $n): mixed { return $n > 0 ? [] : new Bag(); }
function run2(array $cand, mixed $m): void
{
    $idx = $m;
    foreach ($cand as $ck) {
        $k = $ck . '#';
        $idx[$k][] = $ck;
        $idx[$k]['z'] = 1;
    }
    $a = 'nope'; $b = 'q';
    echo "A\n"; var_dump(isset($idx[$a][$b])); echo "B\n";
    unset($idx[$a][$b]);
    var_dump(count($idx));
    $idx['bag'] = new Bag();
    $idx['bag'][] = 5;
    $idx['bag']['w'] = 6;
    var_dump(isset($idx['bag']['w']));
    unset($idx['bag']['w']);
    echo json_encode(array_keys($idx)), "\n";
}
run2(['a', 'b', 'a'], mk(1));
function idx(array $cand): array
{
    $idx = [];
    foreach ($cand as $ck => $unused) {
        $ck = (string)$ck;
        $p = \strpos($ck, '#');
        while ($p !== false) {
            $idx[\substr($ck, 0, $p + 1)][] = $ck;
            $p = \strpos($ck, '#', $p + 1);
        }
    }
    return $idx;
}
var_dump(idx(['a#b#c' => true, 'a#x' => true]));
$m = mk(1); $m['x'] = 1; $p = 'nope'; $q = 'z'; var_dump(isset($m[$p][$q]), $m[$p][$q] ?? 'dflt');
