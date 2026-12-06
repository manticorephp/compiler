<?php
// a cell-element array (array_keys of a map) stored into a typed-element static (`string[]`): converted to the slot class, so a later typed read is not a cell word
final class Args {
    /** @var string[] */
    public static array $weakSyms = [];
    /** @var string[] */
    public static array $libs = [];
    public static bool $link = true;
}
final class Em { /** @var array<string, bool> */ public array $weakSyms = []; }
/** @param string[] $fallback @return string[] */
function sig_list(string $key, array $fallback): array
{
    $p = getenv('NOPE_' . $key);
    if ($p === false) { return $fallback; }
    return explode(',', $p);
}
function weak_flags(array $syms): string
{
    $out = '';
    $seen = [];
    foreach ($syms as $s) {
        $name = (string)$s;
        if ($name === '' || isset($seen[$name])) { continue; }
        $seen[$name] = true;
        $out = $out . ' -U,_' . $name;
    }
    return $out;
}
function link_cmd(): string
{
    $libs = Args::$libs;
    $weak = Args::$weakSyms;
    if (Args::$link) {
        foreach (sig_list('libs', ['pcre2-8', 'ssl']) as $l) { $libs[] = $l; }
        foreach (sig_list('weak', ['__errno_location', 'epoll_create1', 'signalfd']) as $w) { $weak[] = $w; }
    }
    return implode(' ', $libs) . weak_flags($weak);
}
$e = new Em(); $e->weakSyms['dlopen'] = true; $e->weakSyms['getauxval'] = true;
Args::$weakSyms = array_keys($e->weakSyms);
echo link_cmd(), "\n";
$e2 = new Em();
Args::$weakSyms = array_keys($e2->weakSyms);
echo link_cmd(), "\n";
final class H {
    /** @var string[] */
    public array $names = [];
    /** @var int[] */
    public static array $ids = [];
}
function flags(array $syms): string { $o = ''; foreach ($syms as $s) { $o .= ' ' . (string)$s . '/' . strlen((string)$s); } return $o; }
$m = ['a' => true, 'bb' => true];
$h = new H();
$h->names = array_keys($m);
$h->names[] = 'ccc';
echo flags($h->names), "\n";
H::$ids = array_values([3 => 7, 4 => 8]);
H::$ids[] = 9;
echo array_sum(H::$ids), ' ', H::$ids[0] + 1, "\n";
