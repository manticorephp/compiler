<?php
// `@param int $depth` on an untyped parameter whose default is INF: the float default arrives, php checks no docblock
namespace App\Support;

final class Arr {
    /**
     * @param iterable<mixed> $array
     * @param int $depth
     * @return list<mixed>
     */
    public static function flatten($array, $depth = INF): array
    {
        $result = [];
        foreach ($array as $item) {
            if (!\is_array($item)) {
                $result[] = $item;
            } else {
                $values = $depth === 1 ? \array_values($item) : static::flatten($item, $depth - 1);
                foreach ($values as $value) { $result[] = $value; }
            }
        }
        return $result;
    }
}
echo \implode(',', Arr::flatten([1, [2, [3, [4]]], 5])), "\n";
echo \implode(',', \array_map('json_encode', Arr::flatten([1, [2, [3, [4]]], 5], 1))), "\n";
