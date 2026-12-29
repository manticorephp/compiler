<?php

namespace Compile\Native;

use Compile\Mir\FunctionDef;
use Compile\Mir\Module;
use Compile\Mir\Param;
use Compile\Mir\Type;

/**
 * Native libraries (docs/design/native/libraries.md). A library object holds its own functions only; the program that
 * links it holds the one runtime, in the general configuration both compiles are made for ({@see general}).
 *
 * What a library body needs of the stdlib and the prelude (a call, `new X`, a method, an `instanceof`) it reaches
 * through an ADAPTER: an undefined function named by a hash of what it does and of the exact types the library passes.
 * The program generates each one as PHP source ({@see adapters}) and compiles it with everything else, so the two sides
 * never have to infer the same signature for a stdlib function.
 */
final class NativeLib
{
    /** This compile writes a library object. */
    public static bool $building = false;
    /** This program links native library objects. */
    public static bool $linked = false;
    /** An adapter's name: this, then the hash of its record */
    public const PREFIX = '__mcimp_';

    /** @var string[] functions the walk starts from beside `__main`: a library's exports, a program's adapters */
    public static array $roots = [];
    /** @var array<string, bool> symbols defined in another object that may return with an exception pending ({@see EhVerify::leaves}) */
    public static array $leaving = [];
    /** @var array<string, string[]> adapter → its record: kind, target, result hint, parameter hints (`&` by reference, `...` variadic) */
    public static array $imports = [];
    /** @var array<string, bool> runtime helpers the libraries' code was lowered against ({@see Lower::runtimeRoots}) */
    public static array $rt = [];
    /** @var array<string, bool> `class|shape` of the raise helpers the libraries call; shape '' = the plain message raise */
    public static array $raises = [];
    /** @var array<string, bool> per-program functions the libraries call: `cname`, `ocmp`, `tostr`, a `late` helper's symbol */
    public static array $needs = [];
    /**
     * Global functions the libraries' sources call. The front end loads a prelude body for the name a source calls, while an
     * import names what that call became (`var_export` → `__mir_var_export`).
     * @var array<string, bool>
     */
    public static array $calls = [];
    /** @var array<string, string> exported function → its native signature ({@see abi}); a program: as the `.sig` files say */
    public static array $abi = [];
    /** @var string[] the linked libraries' objects */
    public static array $objects = [];
    /** @var string[] system libraries the linked libraries' bindings need */
    public static array $libs = [];
    /** @var string[] C symbols they bind weakly */
    public static array $weak = [];
    /** @var array<string, string> a linking program: library function → the library */
    public static array $from = [];

    /**
     * What is otherwise chosen per program (reference cells, the box size, the trace entry, the exit marker, the ids of
     * closures and markers) takes its general form: a library and every program linking it must agree.
     */
    public static function general(): bool
    {
        return self::$building || self::$linked;
    }

    public static function reset(): void
    {
        self::$building = false;
        self::$linked = false;
        self::$roots = [];
        self::$own = [];
        self::$leaving = [];
        self::$imports = [];
        self::$rt = [];
        self::$raises = [];
        self::$needs = [];
        self::$calls = [];
        self::$abi = [];
        self::$from = [];
        self::$objects = [];
        self::$libs = [];
        self::$weak = [];
        self::$nabi = [];
        // (what the last native front end took from the stdlib is not the next module's)
        StdlibSource::$internal = [];
        \Compile\Mir\Passes\LowerFromAst::$internalFns = [];
        Lower::$exitUsed = false;
    }

    /** A function whose body belongs in the library's object: not the prelude's, the stdlib's or C's. */
    public static function owns(FunctionDef $fd): bool
    {
        return !$fd->isPrelude && !$fd->isExtern && $fd->ffiSymbol === null && $fd->name !== '__main' && !StdlibSource::owns($fd->name)
            && !\str_ends_with($fd->name, '__mc_defaults') && (!\str_starts_with($fd->name, '__mc_') || \str_starts_with($fd->name, '__mc_fuse_'));
    }

    /** @var array<string, bool> the functions this library's object holds: the exports and what their bodies call of its own */
    public static array $own = [];

    /** Fill {@see $own} (a stdlib or prelude body reaches only its like, which are not the library's). @param FunctionDef[] $fns */
    public static function reach(array $fns, ClassTable $ct): void
    {
        /** @var array<string, FunctionDef> $by */
        $by = [];
        foreach ($fns as $fd) {
            if (!isset($by[$fd->name])) {
                $by[$fd->name] = $fd;
            }
        }
        self::$own = [];
        $work = self::$roots;
        while ($work !== []) {
            $name = (string)\array_pop($work);
            $fd = $by[$name] ?? null;
            $cut = \strlen($name) > 1 ? \strpos($name, '__', 1) : false;
            if ($fd === null || isset(self::$own[$name]) || !self::owns($fd) || ($cut !== false && $cut > 0 && $ct->has(\substr($name, 0, $cut)))) {
                continue;
            }
            self::$own[$name] = true;
            /** @var \Compile\Mir\Node[] $st */
            $st = [$fd->body];
            while ($st !== []) {
                $n = \array_pop($st);
                if ($n instanceof \Compile\Mir\Call) {
                    $work[] = $n->function;
                }
                foreach ($n->children() as $c) {
                    $st[] = $c;
                }
            }
        }
    }

    // ── a library's compile ───────────────────────────────────────────

    /** `os-arch` of this compile */
    public static function target(): string
    {
        return (Target::$linux ? 'linux' : 'darwin') . '-' . (Target::$x64 ? 'x86_64' : 'arm64');
    }

    /** `$name`'s exported functions become the walk's roots, `__main` (top-level code a library never runs) is emptied. */
    public static function begin(Module $m): void
    {
        self::$roots = [];
        foreach ($m->typeDecls as $c => $_) {
            // (a class declared inside a block, past StdlibSource::classIn)
            if (!isset(StdlibSource::$internal['c:' . \strtolower(\ltrim((string)$c, '\\'))])) {
                throw new \RuntimeException('it declares ' . \ltrim((string)$c, '\\') . ': a native library cannot hold classes yet');
            }
        }
        foreach ($m->functions as $fd) {
            if ($fd->name === '__main') {
                $fd->body = new \Compile\Mir\Block([], Type::void());
            } elseif (self::owns($fd) && \Manticore\Sig::isExported($m, $fd)) {
                self::$roots[] = $fd->name;
            }
        }
    }

    /** The adapter for `$rec`, noted as an import. @param string[] $rec */
    public static function import(array $rec): string
    {
        $name = self::PREFIX . \substr(\sha1(\implode("\t", $rec)), 0, 16);
        self::$imports[$name] = $rec;
        return $name;
    }

    /** Data no object of this program defines: the drop functions and hooks a library's releases may run */
    public const OPEN = 'nrt_lib_open';

    /** A parameter or result type as a hint an adapter's source spells: '' void; refuses one PHP source cannot name. */
    public static function hint(Type $t): string
    {
        $k = $t->kind;
        if ($k === Type::KIND_VOID) {
            return '';
        }
        if (Lower::isEnum($t)) {
            throw new \RuntimeException('a value of enum ' . \ltrim((string)$t->class, '\\') . ' passed to or from the runtime');
        }
        if ($k === Type::KIND_STRING) {
            return '?string';
        }
        if ($k === Type::KIND_OBJ && ($t->class ?? '') !== '') {
            return ($t->class === 'Ffi\\Ptr' ? '\\' : '?\\') . \ltrim((string)$t->class, '\\');
        }
        $h = $k === Type::KIND_NULL ? 'mixed' : \Manticore\Sig::encodeType($t);
        if ($h === '' || $h === 'closure') {
            throw new \RuntimeException('a value of type ' . $t->toString() . ' passed to or from the runtime');
        }
        return $h;
    }

    /** A parameter in a record: `&` by reference, `!` a reference the callee keeps, `...` packed. */
    public static function paramHint(Param $p): string
    {
        return ($p->byRef ? '&' . ($p->refKept ? '!' : '') : '') . ($p->variadic ? '...' : '') . self::hint($p->type);
    }

    // ── signatures ────────────────────────────────────────────────────

    /** The representation of a value of type `$t`: what a caller and a callee compiled apart must agree on. */
    private static function repr(Type $t): string
    {
        $k = $t->kind;
        if ($k === Type::KIND_ARRAY) {
            return '[' . ($t->element === null ? 'mixed' : self::repr($t->element)) . ']';
        }
        if ($k === Type::KIND_OBJ) {
            return 'object ' . \ltrim((string)$t->class, '\\');
        }
        return $k === Type::KIND_CELL || $k === Type::KIND_CLOSURE ? 'mixed' : $k;
    }

    /** `$fd`'s native signature: parameter representations, by-reference and variadic marks, result. */
    public static function abi(FunctionDef $fd): string
    {
        $ps = [];
        foreach ($fd->params as $p) {
            $ps[] = ($p->byRef ? ($p->refKept ? '&kept ' : '&') : '') . ($p->variadic ? '...' : '') . self::repr($p->type);
        }
        return '(' . \implode(', ', $ps) . '): ' . (RefPlan::retBox($fd) ? '&' : '') . self::repr($fd->returnType)
            . ($fd->usesFuncArgs ? ' +func_get_args' : '') . ($fd->isGenerator ? ' generator' : '');
    }

    /**
     * What inlined copies of the runtime's helpers depend on: a hash of the code generated for the helpers `$roots` reach.
     * Computed on both sides, so a library of a compiler whose runtime differs is refused (after {@see Lower::useExceptions}
     * set the layouts; whether this compile traces crashes changes no inlined helper).
     * @param string[] $roots
     */
    public static function nabi(array $roots): string
    {
        \sort($roots);
        $rt = new Runtime();
        $rt->hasToString = true;
        $rt->dtorsThrow = true;
        $rt->exitUsed = true;
        $trace = CrashTrace::$on;
        CrashTrace::$on = false;
        $h = \hash_init('sha1');
        \hash_update($h, (string)\Compile\MemoryAbi::VERSION);
        foreach ($rt->functions($roots) as $f) {
            \hash_update($h, $f->symbol . "\n" . PartCache::encodeLir($f) . "\n");
        }
        CrashTrace::$on = $trace;
        return \hash_final($h);
    }

    /** The keys a native library adds to its `.sig` object ({@see \Manticore\Sig}): `,"backend":…`. */
    public static function sigKeys(): string
    {
        /** @var string[] $imports */
        $imports = [];
        \ksort(self::$imports);
        foreach (self::$imports as $n => $rec) {
            $imports[] = (string)$n . "\t" . \implode("\t", $rec);
        }
        /** @var string[] $abi */
        $abi = [];
        foreach (self::$abi as $n => $s) {
            $abi[] = (string)$n . "\t" . $s;
        }
        $rt = self::names(self::$rt);
        return \Manticore\Sig::stringLists(['native' => [self::target(), self::nabi($rt)], 'imports' => $imports, 'rt' => $rt,
            'raises' => self::names(self::$raises), 'needs' => self::names(self::$needs), 'calls' => self::names(self::$calls), 'signatures' => $abi]);
    }

    /** @param array<string, bool> $set @return string[] its keys, sorted */
    private static function names(array $set): array
    {
        /** @var string[] $out */
        $out = [];
        foreach ($set as $k => $_) {
            $out[] = (string)$k;
        }
        \sort($out);
        return $out;
    }

    // ── a program linking libraries ───────────────────────────────────

    /** Take in what library `$path`'s `.sig` (`$json`) asks of the program; '' or why it cannot be linked. */
    public static function link(string $json, string $path): string
    {
        $nat = \Manticore\Sig::strListFromJson($json, 'native');
        if ($nat === null || \count($nat) < 2) {
            return $path . ' holds no native object (its library was built with the llvm backend)';
        }
        if ($nat[0] !== self::target()) {
            return $path . ' was built for ' . $nat[0] . ', this program is for ' . self::target();
        }
        self::$linked = true;
        self::$objects[] = $path;
        /** @var string[] $rt */
        $rt = \Manticore\Sig::strListFromJson($json, 'rt') ?? [];
        foreach ($rt as $s) {
            self::$rt[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'raises') ?? [] as $s) {
            self::$raises[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'needs') ?? [] as $s) {
            self::$needs[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'calls') ?? [] as $s) {
            self::$calls[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'signatures') ?? [] as $s) {
            $cut = (int)\strpos($s, "\t");
            $fn = \substr($s, 0, $cut);
            self::$abi[$fn] = \substr($s, $cut + 1);
            self::$from[$fn] = $path;
            self::$leaving[Lower::symbol($fn)] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'imports') ?? [] as $s) {
            $f = \explode("\t", $s);
            self::$imports[$f[0]] = \array_slice($f, 1);
        }
        self::$libs = \array_merge(self::$libs, \Manticore\Sig::libsFromJson($json) ?? []);
        self::$weak = \array_merge(self::$weak, \Manticore\Sig::weakFromJson($json) ?? []);
        self::$nabi[$path] = [$nat[1], $rt];
        return '';
    }

    /** @var array<string, array{0: string, 1: string[]}> library → the runtime hash it was built against, the roots it covers */
    private static array $nabi = [];

    /** Refuses a library whose inlined runtime code is not this compiler's. */
    public static function checkRuntime(): void
    {
        foreach (self::$nabi as $path => [$want, $rt]) {
            if (self::nabi($rt) !== $want) {
                throw new \RuntimeException($path . ' was built by a compiler with another runtime; rebuild the library');
            }
        }
    }

    /** The adapters the libraries import, as one more source unit of the program; each is a walk root. '' when none. */
    public static function adapters(): string
    {
        self::$roots = [];
        $out = '';
        foreach (self::names(self::$calls) as $i => $n) {
            $out .= 'use function ' . $n . ' as ' . self::PREFIX . 'c' . (string)$i . ";\n";
        }
        \ksort(self::$imports);
        foreach (self::$imports as $n => $rec) {
            self::$roots[] = (string)$n;
            $out .= self::adapter((string)$n, $rec);
        }
        foreach (self::$raises as $cs => $_) {
            // what a raise helper builds: the class's constructor must be compiled
            $c = \explode('|', (string)$cs, 2)[0];
            $n = self::PREFIX . 'raise_' . \substr(\sha1($c), 0, 16);
            if (!\in_array($n, self::$roots, true)) {
                self::$roots[] = $n;
                $out .= 'function ' . $n . '(string $a0) { return new \\' . $c . "(\$a0); }\n";
            }
        }
        return $out === '' ? '' : "<?php\n" . $out;
    }

    /** @param string[] $rec */
    private static function adapter(string $name, array $rec): string
    {
        $kind = $rec[0];
        $target = $rec[1];
        $ret = $rec[2];
        $doc = '';
        $sig = [];
        $pass = [];
        for ($i = 3; $i < \count($rec); $i++) {
            $h = $rec[$i];
            $ref = \str_starts_with($h, '&');
            $h = \ltrim($h, '&!');
            $rest = \str_starts_with($h, '...');
            $h = $rest ? \substr($h, 3) : $h;
            $v = '$a' . (string)($i - 3);
            if (\str_ends_with($h, ']') || \str_ends_with($h, '>')) {
                $doc .= ' @param ' . $h . ' ' . $v;
                $h = 'array';
            }
            $sig[] = $h . ' ' . ($ref ? '&' : '') . $v;
            $pass[] = ($rest ? '...' : '') . $v;
        }
        $args = \implode(', ', $pass);
        $tail = \implode(', ', \array_slice($pass, 1));
        $value = $ret !== '';
        $e = match ($kind) {
            'f' => '\\' . $target . '(' . $args . ')',
            'n' => 'new \\' . $target . '(' . $args . ')',
            'm' => '$a0->' . $target . '(' . $tail . ')',
            's' => '\\' . $target . '(' . $args . ')',
            'i' => '$a0 instanceof \\' . \str_replace('|', ' || $a0 instanceof \\', $target),
            'g' => '$a0[$a1]',
            'x' => 'isset($a0[$a1])',
            'u' => 'unset($a0[$a1])',
            'o' => \count($rec) === 6 ? '$a0[$a1] = $a2' : '$a0[] = $a1',
            'c' => '\\count($a0)',
            default => throw new \LogicException('native library: unknown import kind ' . $kind),
        };
        $rh = ': void';
        if (\str_ends_with($ret, ']') || \str_ends_with($ret, '>')) {
            $doc .= ' @return ' . $ret;
            $rh = ': array';
        } elseif ($value) {
            $rh = ': ' . $ret;
        }
        return ($doc === '' ? '' : '/**' . $doc . " */\n") . 'function ' . $name . '(' . \implode(', ', $sig) . ')' . $rh . ' { ' . ($value ? 'return ' : '') . $e . "; }\n";
    }

    /**
     * After the front end: every adapter has the types its library calls it with, every library function the signature its
     * object was compiled for. Throws a refusal naming the first that has not.
     */
    public static function check(Module $m): void
    {
        /** @var array<string, FunctionDef> $by */
        $by = [];
        foreach ($m->functions as $fd) {
            if (isset(self::$imports[$fd->name]) || isset(self::$abi[$fd->name])) {
                $by[$fd->name] = $fd;
            }
        }
        foreach (self::$abi as $fn => $want) {
            $fd = $by[$fn] ?? null;
            if ($fd !== null && ($got = self::abi($fd)) !== $want) {
                throw new \RuntimeException('library function ' . $fn . ' was compiled as ' . $want . ' but is called as ' . $got . ' (' . self::$from[$fn] . ')');
            }
        }
        foreach (self::$imports as $n => $rec) {
            $fd = $by[$n] ?? null;
            if ($fd === null) {
                throw new \LogicException('native library: adapter ' . $n . ' (' . $rec[1] . ') was not compiled');
            }
            $got = [self::hint($fd->returnType)];
            foreach ($fd->params as $p) {
                $got[] = self::paramHint($p);
            }
            $want = \array_slice($rec, 2);
            foreach ($want as $i => $h) {
                if (\str_replace('...', '', $h) !== $got[$i]) {
                    throw new \RuntimeException('a library uses ' . $rec[1] . ' as (' . \implode(', ', \array_slice($want, 1)) . '): ' . $want[0]
                        . ', this program has (' . \implode(', ', \array_slice($got, 1)) . '): ' . $got[0]);
                }
            }
        }
    }
}
