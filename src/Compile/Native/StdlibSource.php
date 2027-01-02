<?php

namespace Compile\Native;

use Lexer\Lexer;
use Lexer\TokenKind;

/**
 * The stdlib for a native compile, as SOURCE: the PHP bodies of `src/Runtime/**.php`
 * that the program can reach, cut out of their files and handed to the front end as one
 * extra unit (`docs/design/native/stdlib.md`). The LLVM path links `lib/manticore_stdlib.o`
 * and sees the stdlib only through its `.sig` externs; native never links that object, so
 * each function it calls must be compiled from its body here.
 *
 * Index: every file is lexed once into top-level units (function, class, const), each with
 * its namespace, its file's `use` lines, its source lines and the identifiers it mentions.
 * Demand: the closure over those identifiers from a root set (the program's identifiers),
 * by bare lowercased name — an over-approximation (a mention is not a call), never an
 * under-approximation inside the stdlib. The native reachable walk prunes the rest; the
 * front end pays for what the closure takes.
 */
final class StdlibSource
{
    /** @var array<string, bool> `f:name` (namespace-qualified, lowercased) of every function the last front end took from the stdlib / prelude/native: php's INTERNAL functions */
    public static array $internal = [];
    /** @var array<string, bool> lowercased global functions the program defines itself that the stdlib defines too (`src/` defining its own `array_filter`): they ARE the internal ones */
    public static array $ownStd = [];

    /** Is MIR function `$name` (a clone `f$mono$…` too) one the last front end took from the stdlib / prelude/native (a function, or a method of such a class)? */
    public static function owns(string $name): bool
    {
        if (self::$internal === []) {
            return false;
        }
        $base = \strtolower(\explode('$', $name)[0]);
        $cut = \strpos($base, '__');
        return isset(self::$internal['f:' . $base]) || ($cut !== false && $cut > 0 && isset(self::$internal['c:' . \substr($base, 0, $cut)]));
    }
    /** The index cache's key: the compiler and every indexed file's path, size and mtime */
    private static string $indexKey = '';

    /** @var array<int, string> unit → namespace */
    private array $ns = [];
    /** @var array<int, string> unit → bare lowercased name */
    private array $name = [];
    /** @var array<int, string> unit → kind: f function, c class-like, k const */
    private array $kind = [];
    /** @var array<int, string> unit → source text */
    private array $text = [];
    /** @var array<int, string[]> unit → identifiers it mentions (bare, lowercased) */
    private array $deps = [];
    /** @var array<int, int> unit → file */
    private array $file = [];
    /** @var array<int, string> file → its `use` statements */
    private array $uses = [];
    /** @var array<string, int[]> bare lowercased name → units */
    private array $byName = [];
    /** the first files are prelude/native's: a function there is compiled with every program */
    private int $nNative = 0;
    /** The library whose functions the program calls instead of compiling them */
    private ?PrebuiltStdlib $prebuilt = null;
    /** @var array<int, string[]> {@see demand} */
    private array $demanded = [];
    /** @var array<string, int[]> like byName, for the prelude's units (kind `p`: dependencies only, no text) */
    private array $pByName = [];

    /**
     * @param string[] $files stdlib sources
     * @param string[] $depFiles `prelude/*.php` sources: their functions and classes are never emitted from here (the
     *        front end loads the prelude itself), but their mentions are the demand of what a routed helper reaches
     */
    public function __construct(array $files, array $depFiles = [])
    {
        foreach ($files as $src) {
            $this->index($src, false);
        }
        foreach ($depFiles as $src) {
            $this->index($src, true);
        }
    }

    /**
     * The stdlib sources (`src/Runtime`, the stdlib build's input; `MANTICORE_STDLIB` overrides) plus the
     * native-only PHP runtime (`prelude/native/*.php`: bodies for codegen builtins the stdlib has no twin of).
     * The index is a pure function of those files and the compiler, so it is kept on disk beside the object
     * cache, keyed by the compiler and every file's path, size and mtime; any cache error is a miss.
     */
    public static function load(): self
    {
        $n = 0;
        $lib = self::read($n);
        $lib->nNative = $n;
        $lib->prebuilt = NativeLib::$building ? null : PrebuiltStdlib::$lib;
        return $lib;
    }

    /** @param int $native out: how many of the files are prelude/native's */
    private static function read(int &$native): self
    {
        /** @var string[] $paths */
        $paths = [];
        $dir = self::sourceDir();
        // prelude/native first: the first file to declare a name wins, and a native body there replaces a
        // stdlib twin that only names the LLVM builtin (`is_numeric`, `gettype`, …)
        $probe = \Manticore\find_prelude_path('native/math.php');
        if ($probe !== '') {
            self::phpFiles(\dirname($probe), $paths);
        }
        $native = \count($paths);
        if ($dir !== '') {
            self::phpFiles($dir, $paths);
        }
        /** @var string[] $depPaths */
        $depPaths = $probe === '' ? [] : self::preludeFiles();
        $key = 'nsi4';
        try {
            $key .= "\0" . \Manticore\self_exe_id();
        } catch (\Throwable $e) {
            $key .= "\0zend";
        }
        foreach (\array_merge($paths, $depPaths) as $p) {
            $key .= "\0" . $p . "\0" . (string)\filesize($p) . "\0" . (string)\filemtime($p);
        }
        $cache = '';
        self::$indexKey = $key;
        try {
            $cache = \dirname(\Manticore\obj_cache_dir()) . '/native-stdlib/' . \sha1($key) . '.idx';
            if (\is_file($cache)) {
                $c = \file_get_contents($cache);
                if (\is_string($c)) {
                    $lib = new self([]);
                    if ($lib->thaw($c)) {
                        return $lib;
                    }
                }
            }
        } catch (\Throwable $e) {
            $cache = '';
        }
        /** @var string[] $files */
        $files = [];
        foreach ($paths as $p) {
            $src = \file_get_contents($p);
            if (\is_string($src)) {
                $files[] = $src;
            }
        }
        /** @var string[] $deps */
        $deps = [];
        foreach ($depPaths as $p) {
            $src = \file_get_contents($p);
            if (\is_string($src)) {
                $deps[] = $src;
            }
        }
        $lib = new self($files, $deps);
        if ($cache !== '') {
            try {
                $d = \dirname($cache);
                if (!\is_dir($d)) {
                    \mkdir($d, 0777, true);
                }
                $txt = $lib->freeze();
                $tmp = $cache . '.tmp' . (string)\getmypid();
                if (\file_put_contents($tmp, $txt) === \strlen($txt)) {
                    \rename($tmp, $cache);
                }
                \Manticore\side_cache_prune($d);
            } catch (\Throwable $e) {
                // not cached
            }
        }
        return $lib;
    }

    /** The stdlib source directory: `MANTICORE_STDLIB`, else `src/Runtime` beside the compiler, else the installed `lib/stdlib`; '' when absent. */
    public static function sourceDir(): string
    {
        $env = \getenv('MANTICORE_STDLIB');
        if (\is_string($env) && $env !== '') {
            return $env;
        }
        $self = \Manticore\self_dir();
        foreach ([$self . '/../src/Runtime', $self . '/Runtime', $self . '/../lib/stdlib', $self . '/lib/stdlib'] as $cand) {
            if ($self !== '' && \is_dir($cand)) {
                return $cand;
            }
        }
        return '';
    }

    /**
     * The program compiles stdlib sources itself (the compiler's own `src/`): its definitions win over the
     * unit's, namespaced ones included.
     * @param string[] $paths
     */
    private static function embeds(array $paths): bool
    {
        $dir = self::sourceDir();
        $dir = $dir === '' ? false : \realpath($dir);
        if ($dir === false) {
            return false;
        }
        foreach ($paths as $p) {
            $rp = $p === '' ? false : \realpath($p);
            if ($rp !== false && \str_starts_with($rp, $dir . '/')) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] `prelude/*.php` (not `native/`: those are indexed as text) */
    public static function preludeFiles(): array
    {
        $probe = \Manticore\find_prelude_path('native/math.php');
        $files = $probe === '' ? [] : \glob(\dirname($probe, 2) . '/*.php');
        if (!\is_array($files)) {
            return [];
        }
        \sort($files);
        return $files;
    }

    /**
     * `*.php` under `$dir`, recursively, in sorted order (the stdlib build's `find | sort`).
     * @param string[] $out
     */
    private static function phpFiles(string $dir, array &$out): void
    {
        $names = \scandir($dir);
        if (!\is_array($names)) {
            return;
        }
        \sort($names);
        foreach ($names as $n) {
            $nm = (string)$n;
            if ($nm === '.' || $nm === '..') {
                continue;
            }
            $p = $dir . '/' . $nm;
            if (\is_dir($p)) {
                self::phpFiles($p, $out);
            } elseif (\str_ends_with($nm, '.php')) {
                $out[] = $p;
            }
        }
    }

    /** The index as text: one record per unit (fields `\x1f`, records `\x1e`), then the files' `use` lines. */
    private function freeze(): string
    {
        $out = (string)\count($this->name) . "\x1e";
        foreach ($this->name as $u => $nm) {
            $out .= $this->ns[$u] . "\x1f" . $nm . "\x1f" . $this->kind[$u] . "\x1f" . (string)$this->file[$u] . "\x1f"
                . \implode(' ', $this->deps[$u]) . "\x1f" . $this->text[$u] . "\x1e";
        }
        foreach ($this->uses as $use) {
            $out .= $use . "\x1e";
        }
        return $out;
    }

    /**
     * `#[Overload('array_fill')] function array_fill__int(…)`: the base name (lowercased) the front end's ResolveOverloads
     * turns a call of into this unit, so a mention of the base demands it (no second front-end round); '' for none.
     */
    private static function overloadOf(string $text): string
    {
        return \preg_match('/#\[\\\\?Manticore\\\\Attr\\\\Overload\(\s*[\'"]([A-Za-z0-9_\\\\]+)[\'"]/', $text, $om) === 1 ? \strtolower(\ltrim($om[1], '\\')) : '';
    }

    private function thaw(string $c): bool
    {
        $recs = \explode("\x1e", $c);
        $n = (int)$recs[0];
        if ($n <= 0 || \count($recs) < $n + 2) {
            return false;
        }
        for ($u = 0; $u < $n; $u++) {
            $f = \explode("\x1f", $recs[$u + 1], 6);
            if (\count($f) !== 6) {
                return false;
            }
            $this->ns[] = $f[0];
            $this->name[] = $f[1];
            $this->kind[] = $f[2];
            $this->file[] = (int)$f[3];
            $this->deps[] = $f[4] === '' ? [] : \explode(' ', $f[4]);
            $this->text[] = $f[5];
            if ($f[2] === 'p') {
                $this->pByName['f:' . $f[1]][] = $u;
                $this->pByName['r:' . $f[1]][] = $u;
                continue;
            }
            if ($f[2] !== 'k') {
                $this->byName['f:' . $f[1]][] = $u;
            }
            if ($f[2] !== 'f') {
                $this->byName['r:' . $f[1]][] = $u;
            }
            if ($f[2] === 'f' && ($ob = self::overloadOf($f[5])) !== '') {
                $this->byName['f:' . $ob][] = $u;
            }
        }
        for ($i = $n + 1; $i < \count($recs) - 1; $i++) {
            $this->uses[] = $recs[$i];
        }
        return true;
    }

    /** A function (or class) unit is defined under bare lowercased name `$n`. */
    public function has(string $n, bool $global = false): bool
    {
        if (!$global) {
            return isset($this->byName['f:' . $n]);
        }
        // an extern spelled without a namespace names a GLOBAL function: `Runtime\Libc\free` does not answer "free"
        foreach ($this->byName['f:' . $n] ?? [] as $u) {
            if ($this->ns[$u] === '') {
                return true;
            }
        }
        return false;
    }

    /** A class (or constant) unit answers a bare mention of `$n` ({@see key}'s `r:`). */
    public function hasRef(string $n): bool
    {
        return isset($this->byName['r:' . $n]);
    }

    /**
     * The demand key of identifier token `$i`: `f:name` for a call / `new` / static access (a
     * function or class unit answers it), `r:name` for any other mention (a class or const unit
     * answers it), '' for a member name. A non-call mention never pulls a function.
     * @param \Lexer\Token[] $toks
     */
    private static function key(array $toks, int $i, int $n): string
    {
        $pk = $i > 0 ? $toks[$i - 1]->kind : '';
        if ($pk === TokenKind::Arrow || $pk === TokenKind::NullsafeArrow || $pk === TokenKind::DoubleColon) {
            return '';
        }
        $nk = $i + 1 < $n ? $toks[$i + 1]->kind : '';
        $name = \strtolower($toks[$i]->lexeme);
        if ($nk === TokenKind::OpenParen || $nk === TokenKind::DoubleColon
            || ($pk === TokenKind::Keyword && \strtolower($toks[$i - 1]->lexeme) === 'new')) {
            return 'f:' . $name;
        }
        return 'r:' . $name;
    }

    /**
     * A string literal in the positions LowerClosures::closureCallees thunks (`fnLits`): a call argument, a stored or
     * returned value, a ternary arm. Not an array element, an array key or an operand.
     * @param \Lexer\Token[] $toks
     */
    private static function argPosition(array $toks, int $i, int $last, int $n): bool
    {
        $pk = $i > 0 ? $toks[$i - 1]->kind : '';
        $nk = $last + 1 < $n ? $toks[$last + 1]->kind : '';
        $before = $pk === TokenKind::OpenParen || $pk === TokenKind::Comma || $pk === TokenKind::Equals || $pk === TokenKind::Question
            || $pk === TokenKind::Colon || ($pk === TokenKind::Keyword && \strtolower($toks[$i - 1]->lexeme) === 'return');
        return $before && ($nk === TokenKind::Comma || $nk === TokenKind::CloseParen || $nk === TokenKind::Semicolon || $nk === TokenKind::Colon);
    }

    /** A string literal as an array element (`['strrev', $f]`, `'k' => 'f'`): a list of callables, if one is called. @param \Lexer\Token[] $toks */
    private static function elemPosition(array $toks, int $i, int $last, int $n): bool
    {
        $pk = $i > 0 ? $toks[$i - 1]->kind : '';
        $nk = $last + 1 < $n ? $toks[$last + 1]->kind : '';
        return ($pk === TokenKind::OpenBracket || $pk === TokenKind::DoubleArrow || $pk === TokenKind::Comma || $pk === TokenKind::OpenParen)
            && ($nk === TokenKind::Comma || $nk === TokenKind::CloseBracket || $nk === TokenKind::CloseParen);
    }

    /** A `yield`: the function is a generator, its objects are of the native class Generator (prelude/native/generators.php). */
    private static function yields(\Lexer\Token $t): bool
    {
        return $t->kind === TokenKind::Keyword && \strtolower($t->lexeme) === 'yield';
    }

    /**
     * Demand keys of a source ({@see key}): the roots. `$consts`: {@see \Compile\Mir\LiteralNames::consts} of the program.
     * @param array<string, string[]> $consts
     * @return array<string, bool>
     */
    public static function mentions(string $src, array $consts = []): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        try {
            $toks = (new Lexer())->scan($src);
        } catch (\Throwable $e) {
            return $out;
        }
        $n = \count($toks);
        /** @var array<string, bool> $lits string literals that spell a function name → one is in an argument position */
        $lits = [];
        /** @var bool[] $arr per open bracket / parenthesis: an array literal's (`[`, `array(`) */
        $arr = [];
        for ($i = 0; $i < $n; $i++) {
            $tk = $toks[$i]->kind;
            if ($tk === TokenKind::OpenBracket || $tk === TokenKind::OpenParen || $tk === TokenKind::OpenBrace) {
                $arr[] = $tk === TokenKind::OpenBracket
                    || ($tk === TokenKind::OpenParen && $i > 0 && \strtolower($toks[$i - 1]->lexeme) === 'array');
            } elseif ($tk === TokenKind::CloseBracket || $tk === TokenKind::CloseParen || $tk === TokenKind::CloseBrace) {
                \array_pop($arr);
            }
            if ($toks[$i]->kind === TokenKind::StringLiteral) {
                // any literal that could name a class: `new $c` / reflection may build it (`k:` keys, {@see source})
                $cl = \strtolower(\ltrim(\substr($toks[$i]->lexeme, 1, -1), '\\'));
                if (\preg_match('/^[a-z_][a-z0-9_]*$/', $cl) === 1) {
                    $out['k:' . $cl] = true;
                }
            }
            $inArr = $arr !== [] && $arr[\count($arr) - 1];
            if (\Compile\Mir\LiteralNames::starts($toks, $i, $n)) {
                // `'debug_' . 'backtrace'`, `P . 'backtrace'`: the name it folds to
                $last = $i;
                foreach (\Compile\Mir\LiteralNames::at($toks, $i, $n, $consts, $last) as $v) {
                    $v = \strtolower(\ltrim($v, '\\'));
                    if ($last > $i && \preg_match('/^[a-z_][a-z0-9_]*$/', $v) === 1
                        && ($inArr ? self::elemPosition($toks, $i, $last, $n) : self::argPosition($toks, $i, $last, $n))) {
                        $lits[$v] = ($lits[$v] ?? false) || !$inArr;
                    }
                }
            }
            if ($toks[$i]->kind === TokenKind::StringLiteral && ($inArr ? self::elemPosition($toks, $i, $i, $n) : self::argPosition($toks, $i, $i, $n))) {
                $lit = \strtolower(\ltrim(\substr($toks[$i]->lexeme, 1, -1), '\\'));
                if (\preg_match('/^[a-z_][a-z0-9_]*$/', $lit) === 1) {
                    $lits[$lit] = ($lits[$lit] ?? false) || !$inArr;
                }
            } elseif ($toks[$i]->kind === TokenKind::Identifier) {
                $k = self::key($toks, $i, $n);
                if ($k !== '') {
                    $out[$k] = true;
                }
            } elseif (self::yields($toks[$i])) {
                $out['r:generator'] = true;
                if ($i + 1 < $n && \strtolower($toks[$i + 1]->lexeme) === 'from') {
                    $out['f:__nat_yf_arr'] = true;
                }
            }
            foreach (Routes::constructHelpers($toks, $i, $n) as $h) {
                $out['f:' . $h] = true;
            }
        }
        foreach ($lits as $lit => $_) {
            // `l:` keys answer nothing by themselves: {@see source} turns them into `f:` once a dynamic call is demanded
            // (an array element of any file: CallableFlow's fallback answers every array string of the program)
            $out['l:' . $lit] = true;
        }
        return $out;
    }

    /**
     * The unit source for roots `$roots`: every unit the closure reaches, minus the global
     * functions / classes the program defines itself (`$own`). '' when nothing is reached.
     * @param array<string, bool> $roots
     * @param array<string, bool> $own lowercased names the program declares
     * A native builtin ({@see Lower::BUILTIN_SET}) is lowered inline, so its stdlib twin is not a demand.
     * @param array<string, bool> $taken out: `f:name` / `c:name` / `k:name` (namespace-qualified, lowercased) per unit taken
     */
    public function source(array $roots, array $own, array &$taken, bool $embedded = false): string
    {
        /** @var array<int, bool> $in */
        $in = [];
        /** @var array<int, bool> $vis */
        $vis = [];
        /** @var string[] $work */
        $work = \array_keys($roots);
        /** @var array<string, bool> $seen */
        $seen = $roots;
        /** @var array<int, int[]> $pFile prelude file id → its units */
        $pFile = [];
        foreach ($this->kind as $u => $k) {
            if ($k === 'p') {
                $pFile[$this->file[$u]][] = $u;
            }
        }
        // a construct of the program's own that reaches any function / class of a loaded prelude file by name (a dynamic
        // call, `new $c` / class or function reflection, unserialize): the file is in the program whole, so every unit of it is a root (`u:`
        // keys). Only the program's roots decide: prelude/native bodies name the dynamic-call family themselves, and taking
        // every sibling for them pulled `debug_backtrace` (and the shadow stack it turns on) into every program
        $wide = isset($roots['f:' . Routes::DYN_CALL]) || isset($roots['f:' . Lower::NEW_DYN]) || isset($roots['f:__nat_refl_fn_find']) || isset($roots['f:unserialize']);
        while (\count($work) > 0) {
            $n = (string)\array_pop($work);
            if ($n === 'f:' . Routes::DYN_CALL) {
                // a dynamic call can name any function by a string: each literal that spells one is thunked ({@see LowerClosures::namedInternals})
                foreach ($roots as $rk => $_) {
                    if (\str_starts_with((string)$rk, 'l:') && !isset($seen['f:' . \substr((string)$rk, 2)])) {
                        $seen['f:' . \substr((string)$rk, 2)] = true;
                        $work[] = 'f:' . \substr((string)$rk, 2);
                    }
                }
            }
            if ($n === 'f:' . Lower::NEW_DYN || $n === 'f:reflectionclass') {
                // `new $c` / reflection build a class a string literal spells ({@see ReflData::roots}): each such class, and what it reaches
                foreach ($roots as $rk => $_) {
                    if (\str_starts_with((string)$rk, 'k:') && !isset($seen['r:' . \substr((string)$rk, 2)])) {
                        $seen['r:' . \substr((string)$rk, 2)] = true;
                        $work[] = 'r:' . \substr((string)$rk, 2);
                    }
                }
            }
            if (\str_starts_with($n, 'f:')) {
                // what the native lowering of this name reaches ({@see Routes})
                foreach (Routes::helpers(\substr($n, 2)) as $h) {
                    if (!isset($seen['f:' . $h])) {
                        $seen['f:' . $h] = true;
                        $work[] = 'f:' . $h;
                    }
                }
            }
            $units = \str_starts_with($n, 'u:') ? [(int)\substr($n, 2)] : \array_merge($this->byName[$n] ?? [], $this->pByName[$n] ?? []);
            foreach ($units as $u) {
                if (isset($vis[$u]) || ($this->kind[$u] !== 'p' && $embedded && $this->ns[$u] !== '') || ($this->kind[$u] !== 'p' && $this->ns[$u] === '' && (isset($own[$this->name[$u]])
                    || ($this->kind[$u] === 'f' && isset(Lower::BUILTIN_SET[$this->name[$u]]))))) {
                    continue;
                }
                $vis[$u] = true;
                if ($this->kind[$u] !== 'p') {
                    $in[$u] = true;
                } elseif ($wide) {
                    self::pushFile($pFile[$this->file[$u]], $seen, $work);
                }
                foreach ($this->published($u) ? $this->demand($u) : $this->deps[$u] as $d) {
                    if (!isset($seen[$d])) {
                        $seen[$d] = true;
                        $work[] = $d;
                    }
                }
            }
        }
        if (\count($in) === 0) {
            return '';
        }
        \ksort($in);
        /** @var array<string, string> $blocks namespace + file → text */
        $blocks = [];
        foreach ($in as $u => $_) {
            $key = $this->ns[$u] . "\0" . (string)$this->file[$u];
            if (!isset($blocks[$key])) {
                $blocks[$key] = $this->uses[$this->file[$u]];
            }
            $blocks[$key] .= ($this->published($u) ? $this->prebuilt->decl[$this->unitKey($u)] : $this->text[$u]) . "\n";
            $taken[$this->unitKey($u)] = true;
        }
        $out = "<?php\n";
        foreach ($blocks as $key => $body) {
            $ns = \substr($key, 0, (int)\strpos($key, "\0"));
            $out .= 'namespace ' . $ns . ($ns === '' ? '' : ' ') . "{\n" . $body . "}\n";
        }
        return $out;
    }

    private function unitKey(int $u): string
    {
        return $this->kind[$u] . ':' . ($this->ns[$u] === '' ? '' : \strtolower($this->ns[$u]) . '\\') . $this->name[$u];
    }

    /** Is unit `$u` compiled in the prebuilt library? */
    private function published(int $u): bool
    {
        return $this->prebuilt !== null && $this->file[$u] >= $this->nNative && isset($this->prebuilt->decl[$this->unitKey($u)]);
    }

    /** The demand keys of a published unit: what the adapters its code needs name, the classes its code does. @return string[] */
    private function demand(int $u): array
    {
        // (a body is reached once, a unit walked in every round)
        if (isset($this->demanded[$u])) {
            return $this->demanded[$u];
        }
        /** @var array<string, bool> $keys */
        $keys = [];
        foreach ($this->prebuilt->take($this->unitKey($u), $keys) as $k) {
            $cut = \strrpos($k, '\\');
            $bare = $cut === false ? \substr($k, 2) : \substr($k, $cut + 1);
            // (declared too: the front end calls some by itself, `printf('%.2f')` becomes `__mc_fmt_f()`)
            $keys[($k[0] === 'f' ? 'f:' : 'r:') . $bare] = true;
            foreach ($this->byName[$k[0] === 'f' ? 'f:' . $bare : 'r:' . $bare] ?? [] as $x) {
                foreach ($this->unitKey($x) === $k ? $this->deps[$x] : [] as $d) {
                    // (a prelude body stands for what the code calls: the program's adapter unit names it)
                    if (isset($this->pByName[$d]) && $d[0] === 'f') {
                        NativeLib::$calls[\substr($d, 2)] = true;
                    }
                    foreach ($this->byName[$d] ?? [] as $y) {
                        if ($this->kind[$y] === 'c') {
                            $keys[$d] = true;
                        }
                    }
                }
            }
        }
        return $this->demanded[$u] = \array_map(\strval(...), \array_keys($keys));
    }

    /**
     * Every unit of one prelude file as a work item (`u:<unit>`).
     * @param int[] $units
     * @param array<string, bool> $seen
     * @param string[] $work
     */
    private static function pushFile(array $units, array &$seen, array &$work): void
    {
        foreach ($units as $u) {
            if (!isset($seen['u:' . (string)$u])) {
                $seen['u:' . (string)$u] = true;
                $work[] = 'u:' . (string)$u;
            }
        }
    }

    /** Does a global-namespace unit define function `$lc` (lowercased)? */
    public function definesFn(string $lc): bool
    {
        foreach ($this->byName['f:' . $lc] ?? [] as $u) {
            if ($this->ns[$u] === '' && $this->kind[$u] === 'f') {
                return true;
            }
        }
        return false;
    }

    /** Does prelude/native define global function `$lc`? */
    private function inPrelude(string $lc): bool
    {
        foreach ($this->byName['f:' . $lc] ?? [] as $u) {
            if ($this->ns[$u] === '' && $this->kind[$u] === 'f' && $this->file[$u] < $this->nNative) {
                return true;
            }
        }
        return false;
    }

    /** No unit yet declares `$name` of `$kind` in namespace `$ns`: the first file read wins (stdlib before prelude/native). */
    private function fresh(string $ns, string $name, string $kind): bool
    {
        foreach ($this->byName[($kind === 'k' ? 'r:' : 'f:') . $name] ?? [] as $u) {
            if ($this->ns[$u] === $ns && $this->kind[$u] === $kind) {
                return false;
            }
        }
        return true;
    }

    private function index(string $src, bool $depsOnly): void
    {
        try {
            $toks = (new Lexer())->scan($src);
        } catch (\Throwable $e) {
            return;
        }
        $lines = \explode("\n", $src);
        $fileId = \count($this->uses);
        $this->uses[] = '';
        $ns = '';
        $n = \count($toks);
        $depth = 0;
        // the depth units sit at: 1 inside a braced `namespace X { … }` (the prelude's style), else 0
        $base = 0;
        $start = -1;
        $startLine = 0;
        $kind = '';
        $name = '';
        /** @var array<string, bool> $deps */
        $deps = [];
        $prevEnd = 0;
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            $k = $t->kind;
            if ($k === TokenKind::OpenTag) {
                $prevEnd = $t->line;
                continue;
            }
            if ($k === TokenKind::Eof || $k === TokenKind::InlineHtml || $k === TokenKind::CloseTag) {
                continue;
            }
            if ($k === TokenKind::CloseBrace && $depth === 1 && $base === 1 && $start < 0) {
                $depth = 0;
                $base = 0;
                $ns = '';
                continue;
            }
            if ($depth === $base && $start < 0) {
                if ($k === TokenKind::DocComment) {
                    continue;
                }
                $start = $i;
                $startLine = $prevEnd + 1;
                $kind = '';
                $name = '';
                $deps = [];
            }
            if ($kind === '' && $depth === $base) {
                $lw = $k === TokenKind::Keyword ? \strtolower($t->lexeme) : '';
                // `function &name(`: a by-ref return
                $fi = $i + 1 < $n && $toks[$i + 1]->kind === TokenKind::Ampersand ? $i + 2 : $i + 1;
                if ($lw === 'function' && $fi < $n && $toks[$fi]->kind === TokenKind::Identifier) {
                    $kind = 'f';
                    $name = \strtolower($toks[$fi]->lexeme);
                } elseif (($lw === 'class' || $lw === 'interface' || $lw === 'trait' || $lw === 'enum') && $i + 1 < $n) {
                    $kind = 'c';
                    $name = \strtolower($toks[$i + 1]->lexeme);
                } elseif ($lw === 'const' && $i + 1 < $n) {
                    $kind = 'k';
                    $name = \strtolower($toks[$i + 1]->lexeme);
                } elseif ($lw === 'use') {
                    $kind = 'u';
                } elseif ($lw === 'namespace') {
                    $kind = 'n';
                    $nsName = '';
                    for ($j = $i + 1; $j < $n && $toks[$j]->kind !== TokenKind::Semicolon && $toks[$j]->kind !== TokenKind::OpenBrace; $j++) {
                        $nsName .= $toks[$j]->lexeme;
                    }
                    $ns = $nsName;
                }
            }
            if ($k === TokenKind::Identifier) {
                $dk = self::key($toks, $i, $n);
                if ($dk !== '') {
                    $deps[$dk] = true;
                }
            } elseif (self::yields($t)) {
                $deps['r:generator'] = true;
            }
            foreach (Routes::constructHelpers($toks, $i, $n) as $h) {
                $deps['f:' . $h] = true;
            }
            $end = false;
            if ($k === TokenKind::OpenBrace && $kind === 'n' && $depth === 0) {
                $depth = 1;
                $base = 1;
                $prevEnd = $t->line;
                $start = -1;
                continue;
            }
            if ($k === TokenKind::OpenBrace) {
                $depth++;
            } elseif ($k === TokenKind::CloseBrace) {
                $depth--;
                $end = $depth === $base && $kind !== 'u' && $kind !== 'k';
            } elseif ($k === TokenKind::Semicolon && $depth === $base) {
                $end = true;
            }
            if (!$end) {
                continue;
            }
            $endLine = $t->line;
            if ($depsOnly) {
                if (($kind === 'f' || $kind === 'c') && $this->fresh($ns, $name, 'p')) {
                    $u = \count($this->name);
                    $this->ns[] = $ns;
                    $this->name[] = $name;
                    $this->kind[] = 'p';
                    $this->text[] = '';
                    $this->deps[] = \array_keys($deps);
                    $this->file[] = $fileId;
                    $this->pByName['f:' . $name][] = $u;
                    $this->pByName['r:' . $name][] = $u;
                }
                $prevEnd = $endLine;
                $start = -1;
                continue;
            }
            $text = \implode("\n", \array_slice($lines, $startLine - 1, $endLine - $startLine + 1));
            if ($kind === 'u') {
                $this->uses[$fileId] .= $text . "\n";
            } elseif (($kind === 'f' || $kind === 'c' || $kind === 'k') && $this->fresh($ns, $name, $kind)) {
                $u = \count($this->name);
                $this->ns[] = $ns;
                $this->name[] = $name;
                $this->kind[] = $kind;
                $this->text[] = $text;
                $this->deps[] = \array_keys($deps);
                $this->file[] = $fileId;
                if ($kind !== 'k') {
                    $this->byName['f:' . $name][] = $u;
                }
                if ($kind !== 'f') {
                    $this->byName['r:' . $name][] = $u;
                }
                if ($kind === 'f' && ($ob = self::overloadOf($text)) !== '') {
                    $this->byName['f:' . $ob][] = $u;
                }
            }
            $prevEnd = $endLine;
            $start = -1;
        }
    }

    /**
     * The front end for a native compile: the program plus the stdlib bodies it can reach, as one
     * extra source unit ({@see \Compile\Native\StdlibSource}; native never links stdlib.o). The roots
     * are the program's identifiers ({@see \Cli\Commands\CompileCommand}, tools/native_dev.php); a stdlib extern the reachable walk still meets (a prelude
     * function's callee) joins them and the front end runs again — at most a few rounds.
     * @param string[] $sources
     * @param string[] $paths
     */
    public static function frontEnd(array $sources, array $paths): ?\Compile\Mir\Module
    {
        $t = \Compile\Stats::begin('native stdlib index');
        $lib = self::load();
        $embedded = self::embeds($paths);
        /** @var array<string, bool> $roots */
        $roots = [];
        /** @var array<string, bool> $own */
        $own = [];
        $consts = \Compile\Mir\LiteralNames::consts($sources);
        foreach ($sources as $s) {
            foreach (self::mentions($s, $consts) as $id => $_) {
                $roots[$id] = true;
            }
            foreach (\Compile\Mir\PreludeDemand::definedFunctions($s) as $fn) {
                // a polyfill's `if (!function_exists('f')) { function f() … }` loses to the stdlib body (the front end
                // folds the guard against the unit's functions), so the unit keeps it
                // a twin that only names the builtin (`function gettype($v) { return \gettype($v); }`, the program being
                // `src/` itself) loses to the unit's native body too: the walk takes the first body, the unit's
                if (\preg_match('/function_exists\s*\(\s*[\'"]\\\\?' . \preg_quote($fn, '/') . '[\'"]/i', $s) !== 1
                    && \preg_match('/function\s+' . \preg_quote($fn, '/') . '\s*\([^)]*\)[^{;]*\{\s*return\s+\\\\?' . \preg_quote($fn, '/') . '\s*\(/i', $s) !== 1) {
                    $own[$fn] = true;
                }
            }
        }
        foreach (PrebuiltStdlib::$building ? NativeLib::$source->classes : [] as $c) {
            $own[\strtolower($c->fqn())] = true;
        }
        foreach (PrebuiltStdlib::$building ? NativeLib::$bodies : [] as $fn => $_) {
            // (one body in the program, which has the prelude's; one a builtin replaces is called by nobody)
            if ($lib->inPrelude(\strtolower((string)$fn)) || \str_starts_with((string)$fn, '__mc_hmap_') || NbufRuntime::op((string)$fn) !== '') {
                unset($own[\strtolower((string)$fn)], NativeLib::$bodies[$fn]);
            }
        }
        self::$ownStd = [];
        foreach ($own as $fn => $_) {
            $lc = \strtolower((string)$fn);
            if (!\str_contains($lc, '\\') && $lib->definesFn($lc)) {
                self::$ownStd[$lc] = true;
            }
        }
        \Compile\Stats::step('native stdlib index', $t, -1, -1);
        // a run-time class name loads the gated prelude families whole (PreludeDemand::dynClassLookup), and unserialize
        // allocates any loaded class by name, so their methods are reachable though the program names none of them
        $demand = new \Compile\Mir\PreludeDemand($sources);
        if ($demand->dynClassLookup()) {
            // the front end injects these families for any run-time class name; one class per family file, taken whole
            // once `$wide` ({@see source})
            if ($demand->callsAny(['unserialize', 'session_start', 'session_decode'])) {
                $roots['f:unserialize'] = true;
            }
            $roots['r:splfileinfo'] = true;
            $roots['r:arrayiterator'] = true;
            $roots['r:datetime'] = true;
        }
        $demand = null;
        /** @var array<string, bool> $first the roots the program itself names */
        $first = $roots;
        // NBE_ROUNDS=1: the static demand must be complete, so no hint may paper over a miss (the native test runner sets it)
        $assert = \getenv('NBE_ROUNDS') === '1';
        $hint = $assert ? '' : self::roundsHint($sources, $paths);
        $had = '';
        if ($hint !== '') {
            $c = @\file_get_contents($hint);
            $had = \is_string($c) ? $c : '';
            foreach (\explode("\n", $had) as $id) {
                if ($id !== '') {
                    $roots[$id] = true;
                }
            }
        }
        $module = null;
        $allExterns = \Manticore\CompileArgs::$externDecls;
        for ($round = 0; $round < 8; $round++) {
            \Compile\Stats::line('native stdlib round ' . (string)$round . ': ' . (string)\count($roots) . ' roots');
            /** @var array<string, bool> $taken */
            $taken = [];
            $unit = $lib->source($roots, $own, $taken, $embedded);
            $adapters = '';
            if ($lib->prebuilt !== null) {
                $adapters = NativeLib::adapters();
                NativeLib::$roots = [...NativeLib::$roots, ...$lib->prebuilt->roots()];
            }
            if (PrebuiltStdlib::$building) {
                $taken += NativeLib::$source->units();
            }
            if (NativeLib::$linked) {
                // (the libraries' adapters stand for the runtime: frames without a file, as the stdlib's)
                foreach (NativeLib::$roots as $r) {
                    $taken['f:' . $r] = true;
                }
            }
            self::$internal = $taken;
            \Compile\Mir\Passes\LowerFromAst::$internalFns = $taken;
            $dump = (string)\getenv('NBE_STDLIB_DUMP');
            if ($dump !== '') {
                // debug: the stdlib unit this round hands the front end
                \Manticore\write_file($dump, $unit);
            }
            $srcs = $sources;
            $pths = $paths;
            if ($unit !== '') {
                \array_unshift($srcs, $unit);
                \array_unshift($pths, '');
                self::dropImportedClasses($taken);
            }
            if ($adapters !== '') {
                \array_unshift($srcs, $adapters);
                \array_unshift($pths, '');
            }
            // the stdlib build's own Monomorphize clones (`f$mono$p0_vec_int`) of a function the unit now
            // defines leave the `.sig` imports: this module mints them again from the body
            /** @var \Parser\Ast\FunctionDecl[] $keepX */
            $keepX = [];
            foreach ($lib->prebuilt === null ? $allExterns : [...$allExterns, ...$lib->prebuilt->externs()] as $xd) {
                $cut = \strpos($xd->name, '$');
                // (a program defining the function itself, as `src/` defines the stdlib's twins, mints them too)
                $base = $cut === false ? '' : \strtolower(\substr($xd->name, 0, $cut));
                if ($cut === false || (!isset($taken['f:' . $base]) && !isset($own[$base]))) {
                    $keepX[] = $xd;
                }
            }
            \Manticore\CompileArgs::$externDecls = $keepX;
            // the previous round's module is garbage before this one is built
            $module = null;
            $module = \Manticore\lower_module($srcs, null, $pths);
            if ($module === null) {
                return null;
            }
            if (NativeLib::$building) {
                NativeLib::begin($module);
            }
            try {
                $externs = Lower::externCallees($module);
            } catch (\RuntimeException $e) {
                // a refusal the walk meets first ends the rounds: the lowering reports it (or a later extern)
                \Compile\Stats::line('native stdlib round ' . (string)$round . ' stopped: ' . $e->getMessage());
                return $module;
            }
            \Compile\Stats::line('native extern walk');
            $more = false;
            /** @var string[] $missed */
            $missed = [];
            if (!isset($roots['r:generator']) && !isset($taken['c:generator']) && Lower::$generatorsReached) {
                // a prelude generator the program reaches without a `yield` of its own: its objects need class Generator
                $roots['r:generator'] = true;
                $more = true;
                $missed[] = 'class Generator';
            }
            foreach ($externs as $name => $_) {
                $bare = \strtolower((string)$name);
                $at = \strrpos($bare, '\\');
                if ($at !== false) {
                    $bare = \substr($bare, $at + 1);
                }
                $mono = \strpos($bare, '$');
                if ($mono !== false) {
                    // a Monomorphize clone (`f$mono$p0_vec_int`) of the stdlib function `f`
                    $bare = \substr($bare, 0, $mono);
                }
                // (a class unit already taken answers a literal thunked as a callee, `class_exists('stdClass')` beside a dynamic call)
                if (!isset($roots['f:' . $bare]) && !($at === false && isset($taken['c:' . $bare])) && !(isset($roots['r:' . $bare]) && $lib->hasRef($bare)) && $lib->has($bare, $at === false)) {
                    $roots['f:' . $bare] = true;
                    $more = true;
                    $missed[] = $bare;
                    \Compile\Stats::line('native stdlib round ' . (string)$round . ' found: ' . $bare . ' (from ' . (string)$name . ')');
                }
            }
            if ($more && $assert) {
                throw new \RuntimeException('native: stdlib demand missed before the first front-end round (Compile\\Native\\Routes): ' . \implode(', ', $missed));
            }
            if (!$more) {
                \Compile\Stats::line('native stdlib rounds: ' . (string)($round + 1) . ($hint !== '' && $had !== '' ? ' (hinted)' : ''));
                $txt = '';
                foreach ($roots as $id => $_) {
                    $txt .= isset($first[$id]) ? '' : (string)$id . "\n";
                }
                if ($hint !== '' && $txt !== $had) {
                    self::writeHint($hint, $txt);
                }
                return $module;
            }
        }
        return $module;
    }

    /**
     * Where the rounds hint for this exact input lives (cache.md §3): the roots the extern rounds added the last
     * time the same sources compiled with the same compiler, stdlib, prelude and `.sig`. Starting from them, the
     * front end runs once instead of once per round. A stale hint is harmless for correctness (the rounds still
     * run until nothing is missing); '' when the compile cache is off.
     * @param string[] $sources
     * @param string[] $paths
     */
    private static function roundsHint(array $sources, array $paths): string
    {
        if (!PartCache::$on || self::$indexKey === '') {
            return '';
        }
        $k = 'nsr1' . "\0" . self::$indexKey . "\0" . (string)\getenv('MANTICORE_MEMORY');
        $probe = \Manticore\find_prelude_path('native/math.php');
        if ($probe !== '') {
            $files = \glob(\dirname($probe, 2) . '/*.php');
            foreach (\is_array($files) ? $files : [] as $p) {
                $k .= "\0" . $p . "\0" . (string)\filesize($p) . "\0" . (string)\filemtime($p);
            }
        }
        foreach (\Manticore\CompileArgs::$externDecls as $xd) {
            $k .= "\0" . $xd->name;
        }
        foreach ($sources as $i => $src) {
            $k .= "\0" . ($paths[$i] ?? '') . "\0" . \sha1($src);
        }
        try {
            return \dirname(\Manticore\obj_cache_dir()) . '/native-stdlib/' . \sha1($k) . '.txt';
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function writeHint(string $path, string $txt): void
    {
        $tmp = $path . '.tmp' . (string)\getmypid();
        if (@\file_put_contents($tmp, $txt) === \strlen($txt)) {
            @\rename($tmp, $path);
        } else {
            @\unlink($tmp);
        }
    }

    /**
     * A stdlib class the unit now declares is no longer imported from the `.sig`: the front end
     * refuses a program that redeclares a class its libraries export.
     * @param array<string, bool> $taken
     */
    private static function dropImportedClasses(array $taken): void
    {
        /** @var array<string, \Compile\Mir\ExternClassMeta> $meta */
        $meta = [];
        foreach (\Manticore\CompileArgs::$externClassMeta as $k => $m) {
            if (!isset($taken['c:' . \strtolower(\ltrim($m->name, '\\'))])) {
                $meta[(string)$k] = $m;
            }
        }
        \Manticore\CompileArgs::$externClassMeta = $meta;
        /** @var \Parser\Ast\ClassDecl[] $keep */
        $keep = [];
        foreach (\Manticore\CompileArgs::$externClassDecls as $cd) {
            if (!isset($taken['c:' . \strtolower(\ltrim($cd->name, '\\'))])) {
                $keep[] = $cd;
            }
        }
        \Manticore\CompileArgs::$externClassDecls = $keep;
    }
}
