<?php
// PHP twins of the __mc_hmap_* builtins (insertion-ordered hash table).
// The LLVM path lowers each name as a builtin and shadows these bodies; the native backend compiles them.
// A handle names one __McHMapT; the registry maps handles to tables (objects: no by-ref plumbing).

function __mc_hmap_ekey(mixed $k): string
{
    if (\is_int($k)) { return 'i' . $k; }
    if (\is_string($k)) { return 's' . $k; }
    return 'o' . \spl_object_id($k);
}

final class __McHMapT
{
    /** @var mixed[] */
    public array $k = [];
    /** @var mixed[] */
    public array $v = [];
    /** @var bool[] */
    public array $alive = [];
    /** @var array<string, int> */
    public array $ix = [];
    public int $len = 0;
    public int $epoch = 0;
    public int $set = 0;
}

final class __McHMap
{
    /** @var array<int, __McHMapT> */
    public static array $t = [];
    public static int $next = 0;
}

function __mc_hmap_tab(int $h): __McHMapT
{
    if (!isset(__McHMap::$t[$h])) { __McHMap::$t[$h] = new __McHMapT(); }
    return __McHMap::$t[$h];
}

function __mc_hmap_alloc(int $isSet): int
{
    __McHMap::$next++;
    $t = new __McHMapT();
    $t->set = $isSet;
    __McHMap::$t[__McHMap::$next] = $t;
    return __McHMap::$next;
}

function __mc_hmap_free(int $h): void { unset(__McHMap::$t[$h]); }
function __mc_hmap_len(int $h): int { return __mc_hmap_tab($h)->len; }
function __mc_hmap_epoch(int $h): int { return __mc_hmap_tab($h)->epoch; }

function __mc_hmap_find(int $h, mixed $key): int
{
    if (!\is_int($key) && !\is_string($key) && !\is_object($key)) { return -2; }
    return __mc_hmap_tab($h)->ix[__mc_hmap_ekey($key)] ?? -1;
}

function __mc_hmap_key(int $h, int $e): mixed { return __mc_hmap_tab($h)->k[$e]; }
function __mc_hmap_val(int $h, int $e): mixed { $t = __mc_hmap_tab($h); return $t->set !== 0 ? null : $t->v[$e]; }

function __mc_hmap_put(int $h, mixed $key, mixed $val): int
{
    if (!\is_int($key) && !\is_string($key) && !\is_object($key)) { return -2; }
    $t = __mc_hmap_tab($h);
    $ek = __mc_hmap_ekey($key);
    if (isset($t->ix[$ek])) {
        if ($t->set === 0) {
            // the replaced value dies after the store: its destructor may re-enter the map
            $e = $t->ix[$ek];
            $old = $t->v[$e];
            $t->v[$e] = $val;
            $old = null;
        }
        return 0;
    }
    $used = \count($t->k);
    if ($used >= 8 && ($used - $t->len) * 2 > $t->len) { __mc_hmap_compact($t); $used = \count($t->k); }
    $t->k[] = $key; $t->v[] = $t->set !== 0 ? null : $val; $t->alive[] = true;
    $t->ix[$ek] = $used; $t->len++; $t->epoch++;
    return 1;
}

function __mc_hmap_compact(__McHMapT $t): void
{
    $k = []; $v = []; $ix = [];
    foreach ($t->alive as $e => $a) {
        if ($a) { $ix[__mc_hmap_ekey($t->k[$e])] = \count($k); $k[] = $t->k[$e]; $v[] = $t->v[$e]; }
    }
    $t->k = $k; $t->v = $v; $t->ix = $ix;
    $t->alive = \array_fill(0, \count($k), true);
    $t->epoch++;
}

function __mc_hmap_delat(int $h, int $e): int
{
    $t = __mc_hmap_tab($h);
    unset($t->ix[__mc_hmap_ekey($t->k[$e])]);
    $old = $t->v[$e];
    $t->alive[$e] = false; $t->k[$e] = null; $t->v[$e] = null; $t->len--;
    $old = null;
    return 1;
}

function __mc_hmap_del(int $h, mixed $key): int
{
    if (!\is_int($key) && !\is_string($key) && !\is_object($key)) { return 0; }
    $t = __mc_hmap_tab($h);
    $ek = __mc_hmap_ekey($key);
    if (!isset($t->ix[$ek])) { return 0; }
    $e = $t->ix[$ek];
    unset($t->ix[$ek]);
    $old = $t->v[$e];
    $t->alive[$e] = false; $t->k[$e] = null; $t->v[$e] = null; $t->len--;
    $old = null;
    return 1;
}

function __mc_hmap_next(int $h, int $e): int
{
    $t = __mc_hmap_tab($h);
    for ($n = \count($t->alive); $e < $n; $e++) { if ($t->alive[$e]) { return $e; } }
    return -1;
}

function __mc_hmap_clear(int $h): void
{
    $t = __mc_hmap_tab($h);
    $old = $t->v;
    $t->k = []; $t->v = []; $t->alive = []; $t->ix = []; $t->len = 0; $t->epoch++;
    $old = null;
}

function __mc_hmap_clone(int $h): int
{
    $src = __mc_hmap_tab($h);
    $n = __mc_hmap_alloc($src->set);
    $t = __mc_hmap_tab($n);
    $t->k = $src->k; $t->v = $src->v; $t->alive = $src->alive; $t->ix = $src->ix; $t->len = $src->len; $t->epoch = $src->epoch;
    return $n;
}
