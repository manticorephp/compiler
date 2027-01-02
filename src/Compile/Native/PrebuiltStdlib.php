<?php

namespace Compile\Native;

use Manticore\Sig;

/**
 * The stdlib as a native library (docs/design/native/libraries.md, "The stdlib"): off unless `NBE_STDLIB` names its object.
 * {@see StdlibSource} then hands the front end the library's declaration in place of the body of each function the program
 * can reach, and the program compiles only the adapters those functions' code needs: the `.sig` says per function what it
 * calls (`demand`), and the linker drops the rest of the object.
 */
final class PrebuiltStdlib
{
    /** This compile writes the stdlib's own object. */
    public static bool $building = false;

    /** @var array<string, string> building: function → its `.sig` entry, as JSON ({@see Sig::emitModule}) */
    public static array $entries = [];
    /** @var array<string, string> building: C symbol → the library it is in, `!` before one bound weakly */
    public static array $bindings = [];
    /** @var array<string, bool> classes the stdlib builds by a name it spells (`$c = 'Filter\\FilterFailedException'; new $c`) */
    public static array $builds = [];
    /** @var string[] building: `f:strlen` / `c:hashcontext`, a tab, the declaration */
    public static array $units = [];

    /** @var array<string, string> unit → its declaration */
    public array $decl = [];
    /** @var array<string, string[]> unit → the compiled bodies its declaration calls */
    private array $bodies = [];
    /** @var array<string, string> compiled body → the function or method (`C__m`) */
    private array $ofBody = [];
    /** @var array<string, string> compiled body → its `.sig` entry */
    private array $entry = [];
    /** @var array<string, string> */
    private array $signature = [];
    /** @var string[] */
    private array $tags = [];
    /** @var array<string, string> compiled body → what it needs: indexes into {@see $tags} */
    private array $demand = [];
    /** @var array<string, string[]> */
    private array $imports = [];
    /** @var array<string, string> */
    private array $slots = [];
    /** @var array<string, bool> compiled bodies the program reaches */
    private array $reached = [];

    /** @var array<string, bool> functions the runtime's helpers call by name */
    private array $roots = [];

    private function __construct(private string $path)
    {
    }

    /** The object `NBE_STDLIB` names, '' for none. */
    public static function path(): string
    {
        return (string)(\getenv('NBE_STDLIB') ?: '');
    }

    /** The library of the program being compiled, null for none */
    public static ?self $lib = null;

    /** Read the library {@see path} names; throws when it cannot serve this compile. */
    public static function open(): void
    {
        self::$lib = null;
        $path = self::path();
        if ($path === '') {
            return;
        }
        $json = (string)\Manticore\read_file($path . '.sig');
        $nat = $json === '' ? null : Sig::strListFromJson($json, 'native');
        if ($nat === null || Sig::strListFromJson($json, 'demand') === null || $nat[0] !== NativeLib::target()) {
            throw new \RuntimeException('NBE_STDLIB: ' . $path . ' is no native stdlib for ' . NativeLib::target());
        }
        $l = new self($path);
        $l->tags = Sig::strListFromJson($json, 'tags') ?? [];
        foreach (Sig::strListFromJson($json, 'units') ?? [] as $s) {
            $cut = (int)\strpos($s, "\t");
            $l->decl[\substr($s, 0, $cut)] = \substr($s, $cut + 1);
        }
        $l->signature = self::table($json, 'signatures');
        $l->demand = self::table($json, 'demand');
        $l->entry = self::table($json, 'entries');
        $l->slots = self::table($json, 'slots');
        foreach (Sig::strListFromJson($json, 'imports') ?? [] as $s) {
            $f = \explode("\t", $s);
            $l->imports[$f[0]] = \array_slice($f, 1);
        }
        foreach (self::table($json, 'forwards') as $fn => $body) {
            $l->ofBody[$body] = (string)$fn;
            $l->bodies[$l->unitOf((string)$fn)][] = $body;
        }
        NativeLib::expect($path, $nat[1], Sig::strListFromJson($json, 'rt') ?? []);
        self::$builds = \array_fill_keys(Sig::strListFromJson($json, 'builds') ?? [], true);
        self::$lib = $l;
    }

    /** The lines `key<TAB>rest` of list `$key`. @return array<string, string> */
    private static function table(string $json, string $key): array
    {
        /** @var array<string, string> $out */
        $out = [];
        foreach (Sig::strListFromJson($json, $key) ?? [] as $s) {
            $cut = (int)\strpos($s, "\t");
            $out[\substr($s, 0, $cut)] = \substr($s, $cut + 1);
        }
        return $out;
    }

    /** The unit function or method (`C__m`) `$fn` is declared in. */
    public function unitOf(string $fn): string
    {
        $lc = \strtolower($fn);
        for ($i = \strlen($lc) > 1 ? \strpos($lc, '__', 1) : false; $i !== false; $i = \strpos($lc, '__', $i + 1)) {
            if (isset($this->decl['c:' . \substr($lc, 0, $i)])) {
                return 'c:' . \substr($lc, 0, $i);
            }
        }
        return 'f:' . $lc;
    }

    /**
     * The program takes unit `$unit`: what the compiled bodies behind its declaration need becomes the program's to provide.
     * @param array<string, bool> $keys out: demand keys ({@see StdlibSource::mentions}) of the adapters' source
     * @return string[] the units whose code is reached for the first time
     */
    public function take(string $unit, array &$keys): array
    {
        /** @var array<string, bool> $units */
        $units = [];
        if ($unit[0] === 'c') {
            $c = \substr($unit, 2);
            foreach ($this->slots as $n => $s) {
                if (\strtolower((string)$n) === $c) {
                    NativeLib::$classes[(string)$n] = $this->path;
                    NativeLib::$published[(string)$n] = true;
                    NativeLib::$layouts[(string)$n] = $s;
                }
            }
        }
        $work = $this->bodies[$unit] ?? [];
        while ($work !== []) {
            $b = \array_pop($work);
            if (isset($this->reached[$b])) {
                continue;
            }
            $this->reached[$b] = true;
            $fn = $this->ofBody[$b];
            $units[$this->unitOf($fn)] = true;
            NativeLib::linked($fn, $b, $this->signature[$b], $this->path);
            foreach (\explode(' ', $this->demand[$b] ?? '') as $i) {
                if ($i === '') {
                    continue;
                }
                $t = $this->tags[(int)$i];
                $v = \substr($t, 1);
                if ($t[0] === 'f') {
                    $work[] = $v;
                } elseif ($t[0] === 'i') {
                    if (!isset(NativeLib::$imports[$v])) {
                        NativeLib::$imports[$v] = $this->imports[$v];
                        $keys += StdlibSource::mentions("<?php\n" . NativeLib::adapter($v, $this->imports[$v]));
                    }
                } elseif ($t[0] === 'd') {
                    $this->roots[$this->ofBody[$v]] = true;
                    $k = $this->unitOf($this->ofBody[$v]);
                    $cut = \strrpos($k, '\\');
                    $keys['f:' . ($cut === false ? \substr($k, 2) : \substr($k, $cut + 1))] = true;
                } elseif ($t[0] === 'r') {
                    NativeLib::$rt[$v] = true;
                } elseif ($t[0] === 'n') {
                    NativeLib::$needs[$v] = true;
                } elseif ($t[0] === 'e') {
                    NativeLib::$raises[$v] = true;
                } elseif ($t[0] === 'u') {
                    NativeLib::$uses[$v] = true;
                } elseif ($t[0] === 'l') {
                    NativeLib::$libs[] = $v;
                } elseif ($t[0] === 'w') {
                    NativeLib::$weak[] = $v;
                }
            }
        }
        if (!NativeLib::$linked && $this->reached !== []) {
            NativeLib::$linked = true;
            NativeLib::$objects[] = $this->path;
        }
        return \array_map(\strval(...), \array_keys($units));
    }

    /** The declarations no call of the program's own need name. @return string[] */
    public function roots(): array
    {
        return \array_map(\strval(...), \array_keys($this->roots));
    }

    /** The compiled bodies the program reaches, as extern functions. @return \Parser\Ast\FunctionDecl[] */
    public function externs(): array
    {
        $fns = [];
        foreach ($this->reached as $b => $_) {
            $fns[] = $this->entry[$b];
        }
        return $fns === [] ? [] : Sig::declsFromJson('{"functions":[' . \implode(',', $fns) . ']}');
    }

    // ── writing it ────────────────────────────────────────────────────

    /**
     * What each published function needs of the program, by the symbols its code (the runtime's helpers not inlined yet) and
     * the data it holds name; a published one it calls stands for its own needs.
     * @param LirFunc[] $lirs
     * @param LirFunc[] $helpers the runtime's: the program's own, which call its declarations
     * @param array<string, bool> $data the library's data symbols
     * @param array<string, array<int, string>> $relocs
     * @param array<string, string> $tagOf undefined symbol → its tag
     * @return array<string, string[]> the `.sig` keys
     */
    public static function demand(array $lirs, array $helpers, array $data, array $relocs, array $tagOf): array
    {
        /** @var array<string, array<string, bool>> $to */
        $to = [];
        foreach ($relocs as $s => $rows) {
            foreach ($rows as $r) {
                $to[$s][$r] = true;
            }
        }
        foreach ([...$lirs, ...$helpers] as $f) {
            $to[$f->symbol] = [];
            foreach (Skel::ops($f) as $op) {
                if ($op->sym !== '' && ($op->op === 'call' || $op->op === 'adr')) {
                    $to[$f->symbol][$op->sym] = true;
                }
            }
        }
        /** @var array<string, string> $body symbol → published body */
        $body = [];
        foreach (NativeLib::$abi as $b => $_) {
            $body[Lower::symbol((string)$b)] = (string)$b;
        }
        /** @var array<string, int> $index */
        $index = [];
        /** @var string[] $lines */
        $lines = [];
        foreach ($body as $sym => $b) {
            /** @var array<string, bool> $seen */
            $seen = [$sym => true];
            /** @var array<string, bool> $declared units a helper calls */
            $declared = [];
            $work = [$sym];
            /** @var int[] $need */
            $need = [];
            while ($work !== []) {
                $from = (string)\array_pop($work);
                $helper = \str_starts_with($from, '__nrt_');
                foreach ($to[$from] ?? [] as $s => $_) {
                    $s = (string)$s;
                    if ($helper && !isset($body[$s]) && !\str_starts_with($s, '__nrt_') && !\in_array(($tagOf[$s] ?? ' ')[0], ['n', 'u'], true)) {
                        // (what else it names of the runtime comes with it)
                        continue;
                    }
                    if ($helper && isset($body[$s])) {
                        $declared[$body[$s]] = true;
                        continue;
                    }
                    if (isset($seen[$s])) {
                        continue;
                    }
                    $seen[$s] = true;
                    $c = self::$bindings[Target::plain($s)] ?? '';
                    if (isset($body[$s])) {
                        $t = 'f' . $body[$s];
                    } elseif (!\str_starts_with($s, '__nrt_') && (isset($to[$s]) || isset($data[$s]))) {
                        $work[] = $s;
                        continue;
                    } elseif (\str_starts_with($s, '__nrt_')) {
                        $t = $helper ? '' : 'r' . $s;
                        $work[] = $s;
                    } elseif ($c !== '' && $c !== '!') {
                        $t = $c[0] === '!' ? '' : 'l' . $c;
                    } else {
                        $t = $tagOf[$s] ?? '';
                    }
                    foreach ($c !== '' && $c[0] === '!' ? ['w' . Target::plain($s), \strlen($c) > 1 ? 'l' . \substr($c, 1) : ''] : [$t] as $t) {
                        if ($t !== '') {
                            $index[$t] ??= \count($index);
                            $need[$index[$t]] = $index[$t];
                        }
                    }
                }
            }
            foreach ($declared as $d => $_) {
                $t = 'd' . (string)$d;
                $index[$t] ??= \count($index);
                $need[$index[$t]] = $index[$t];
            }
            \sort($need);
            $lines[] = $b . "\t" . \implode(' ', $need);
        }
        /** @var string[] $entries */
        $entries = [];
        foreach (self::$entries as $n => $e) {
            $entries[] = (string)$n . "\t" . $e;
        }
        return ['tags' => \array_map(\strval(...), \array_keys($index)), 'demand' => $lines, 'units' => self::$units, 'entries' => $entries,
            'builds' => \array_map(\strval(...), \array_keys(self::$builds))];
    }
}
