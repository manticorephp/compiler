<?php
class Arr {
    public static function &getRef(array &$array, string|int|array $key): mixed
    {
        foreach (is_array($key) ? $key : [$key] as $k) {
            if (is_array($array) || $array === null) {
                $array = &$array[$k];
            } else {
                throw new InvalidArgumentException('Traversed item is not an array.');
            }
        }
        return $array;
    }
}
$a = ['x' => ['y' => 1]];
$r = &Arr::getRef($a, ['x', 'y']);
$r = 5;
echo json_encode($a), "\n";
$z = &Arr::getRef($a, 'n');
$z = 'new';
echo json_encode($a), "\n";
