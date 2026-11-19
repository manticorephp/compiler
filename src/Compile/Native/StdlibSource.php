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

    /** @param string[] $files stdlib sources */
    public function __construct(array $files)
    {
        foreach ($files as $src) {
            $this->index($src);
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
        /** @var string[] $paths */
        $paths = [];
        $env = \getenv('MANTICORE_STDLIB');
        $dir = \is_string($env) && $env !== '' ? $env : '';
        if ($dir === '') {
            $self = \Manticore\self_dir();
            foreach ([$self . '/../src/Runtime', $self . '/Runtime'] as $cand) {
                if ($self !== '' && $dir === '' && \is_dir($cand)) {
                    $dir = $cand;
                }
            }
        }
        // prelude/native first: the first file to declare a name wins, and a native body there replaces a
        // stdlib twin that only names the LLVM builtin (`is_numeric`, `gettype`, …)
        $probe = \Manticore\find_prelude_path('native/math.php');
        if ($probe !== '') {
            self::phpFiles(\dirname($probe), $paths);
        }
        if ($dir !== '') {
            self::phpFiles($dir, $paths);
        }
        $key = 'nsi2';
        try {
            $key .= "\0" . \Manticore\self_exe_id();
        } catch (\Throwable $e) {
            $key .= "\0zend";
        }
        foreach ($paths as $p) {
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
        $lib = new self($files);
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
            if ($f[2] !== 'k') {
                $this->byName['f:' . $f[1]][] = $u;
            }
            if ($f[2] !== 'f') {
                $this->byName['r:' . $f[1]][] = $u;
            }
        }
        for ($i = $n + 1; $i < \count($recs) - 1; $i++) {
            $this->uses[] = $recs[$i];
        }
        return true;
    }

    /** A function (or class) unit is defined under bare lowercased name `$n`. */
    public function has(string $n): bool
    {
        return isset($this->byName['f:' . $n]);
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

    /** A `yield`: the function is a generator, its objects are of the native class Generator (prelude/native/generators.php). */
    private static function yields(\Lexer\Token $t): bool
    {
        return $t->kind === TokenKind::Keyword && \strtolower($t->lexeme) === 'yield';
    }

    /**
     * Demand keys of a source ({@see key}): the roots.
     * @return array<string, bool>
     */
    public static function mentions(string $src): array
    {
        /** @var array<string, bool> $out */
        $out = [];
        try {
            $toks = (new Lexer())->scan($src);
        } catch (\Throwable $e) {
            return $out;
        }
        $n = \count($toks);
        for ($i = 0; $i < $n; $i++) {
            if ($toks[$i]->kind === TokenKind::Identifier) {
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
        }
        return $out;
    }

    /**
     * The unit source for roots `$roots`: every unit the closure reaches, minus the global
     * functions / classes the program defines itself (`$own`). '' when nothing is reached.
     * @param array<string, bool> $roots
     * @param array<string, bool> $own lowercased names the program declares
     * A native builtin ({@see Lower::BUILTIN_SET}) is lowered inline, so its stdlib twin is not a demand.
     * @param array<string, bool> $taken out: `f:name` / `c:name` (namespace-qualified, lowercased) per unit taken
     */
    public function source(array $roots, array $own, array &$taken): string
    {
        /** @var array<int, bool> $in */
        $in = [];
        /** @var string[] $work */
        $work = \array_keys($roots);
        /** @var array<string, bool> $seen */
        $seen = $roots;
        while (\count($work) > 0) {
            $n = (string)\array_pop($work);
            if (!isset($this->byName[$n])) {
                continue;
            }
            foreach ($this->byName[$n] as $u) {
                if (isset($in[$u]) || ($this->ns[$u] === '' && (isset($own[$this->name[$u]])
                    || ($this->kind[$u] === 'f' && isset(Lower::BUILTIN_SET[$this->name[$u]]))))) {
                    continue;
                }
                $in[$u] = true;
                foreach ($this->deps[$u] as $d) {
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
            $blocks[$key] .= $this->text[$u] . "\n";
            if ($this->kind[$u] !== 'k') {
                $taken[$this->kind[$u] . ':' . ($this->ns[$u] === '' ? '' : \strtolower($this->ns[$u]) . '\\') . $this->name[$u]] = true;
            }
        }
        $out = "<?php\n";
        foreach ($blocks as $key => $body) {
            $ns = \substr($key, 0, (int)\strpos($key, "\0"));
            $out .= 'namespace ' . $ns . ($ns === '' ? '' : ' ') . "{\n" . $body . "}\n";
        }
        return $out;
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

    private function index(string $src): void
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
            if ($depth === 0 && $start < 0) {
                if ($k === TokenKind::DocComment) {
                    continue;
                }
                $start = $i;
                $startLine = $prevEnd + 1;
                $kind = '';
                $name = '';
                $deps = [];
            }
            if ($kind === '' && $depth === 0) {
                $lw = $k === TokenKind::Keyword ? \strtolower($t->lexeme) : '';
                if ($lw === 'function' && $i + 1 < $n && $toks[$i + 1]->kind === TokenKind::Identifier) {
                    $kind = 'f';
                    $name = \strtolower($toks[$i + 1]->lexeme);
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
            $end = false;
            if ($k === TokenKind::OpenBrace) {
                $depth++;
            } elseif ($k === TokenKind::CloseBrace) {
                $depth--;
                $end = $depth === 0 && $kind !== 'u' && $kind !== 'k';
            } elseif ($k === TokenKind::Semicolon && $depth === 0) {
                $end = true;
            }
            if (!$end) {
                continue;
            }
            $endLine = $t->line;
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
        /** @var array<string, bool> $roots */
        $roots = [];
        /** @var array<string, bool> $own */
        $own = [];
        foreach ($sources as $s) {
            foreach (self::mentions($s) as $id => $_) {
                $roots[$id] = true;
                $bi = \substr((string)$id, 2);
                foreach (Lower::DEMAND[$bi] ?? [] as $dn) {
                    $roots['f:' . $dn] = true;
                }
            }
            foreach (\Compile\Mir\PreludeDemand::definedFunctions($s) as $fn) {
                $own[$fn] = true;
            }
        }
        \Compile\Stats::step('native stdlib index', $t, -1, -1);
        /** @var array<string, bool> $first the roots the program itself names */
        $first = $roots;
        $hint = self::roundsHint($sources, $paths);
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
            $unit = $lib->source($roots, $own, $taken);
            self::$internal = $taken;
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
            // the stdlib build's own Monomorphize clones (`f$mono$p0_vec_int`) of a function the unit now
            // defines leave the `.sig` imports: this module mints them again from the body
            /** @var \Parser\Ast\FunctionDecl[] $keepX */
            $keepX = [];
            foreach ($allExterns as $xd) {
                $cut = \strpos($xd->name, '$');
                if ($cut === false || !isset($taken['f:' . \strtolower(\substr($xd->name, 0, $cut))])) {
                    $keepX[] = $xd;
                }
            }
            \Manticore\CompileArgs::$externDecls = $keepX;
            $module = \Manticore\lower_module($srcs, null, $pths);
            if ($module === null) {
                return null;
            }
            try {
                $externs = Lower::externCallees($module);
            } catch (\RuntimeException $e) {
                return $module;
            }
            $more = false;
            if (!isset($roots['r:generator'])) {
                foreach ($module->functions as $fd) {
                    if ($fd->isGenerator) {
                        // a prelude generator (the program itself has no `yield`): its objects need class Generator
                        $roots['r:generator'] = true;
                        $more = true;
                        break;
                    }
                }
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
                if (!isset($roots['f:' . $bare]) && $lib->has($bare)) {
                    $roots['f:' . $bare] = true;
                    $more = true;
                    \Compile\Stats::line('native stdlib round ' . (string)$round . ' found: ' . $bare . ' (from ' . (string)$name . ')');
                }
            }
            if (!$more) {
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
