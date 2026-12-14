<?php
// a self-recursive method swapping two elements of a copied array param returns the unswapped order on LLVM
// issue: #939
class Router {
    /**
     * @param  array  $middleware
     * @return array
     */
    public static function uniqueMiddleware(array $middleware)
    {
        $seen = [];
        $result = [];
        foreach ($middleware as $value) {
            $key = \is_object($value) ? \spl_object_id($value) : $value;
            if (!isset($seen[$key])) { $seen[$key] = true; $result[] = $value; }
        }
        return $result;
    }
}
class Sorted {
    /** @var array<int, mixed> */
    public array $items = [];
    public function __construct(array $priorityMap, $middlewares) { $this->items = $this->sortMiddleware($priorityMap, $middlewares); }
    /**
     * @param  array  $priorityMap
     * @param  array  $middlewares
     * @return array
     */
    protected function sortMiddleware($priorityMap, $middlewares)
    {
        $lastIndex = 0;
        foreach ($middlewares as $index => $middleware) {
            if (!\is_string($middleware)) { continue; }
            $priorityIndex = \array_search($middleware, $priorityMap);
            if ($priorityIndex !== false) {
                if (isset($lastPriorityIndex) && $priorityIndex < $lastPriorityIndex) {
                    $m = $middlewares;
                    [$m[$index], $m[$lastIndex]] = [$m[$lastIndex], $m[$index]];
                    return $this->sortMiddleware($priorityMap, \array_values($m));
                }
                $lastIndex = $index;
                $lastPriorityIndex = $priorityIndex;
            }
        }
        return Router::uniqueMiddleware($middlewares);
    }
}
$s = new Sorted(['a', 'b', 'c'], ['x', 'c', 'b', 'a', 'c', 7]);
echo \implode(',', $s->items), "\n";
