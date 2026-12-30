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
    /** The classes of the library being compiled, as its source declares them */
    public static ?LibSource $source = null;
    /** @var array<string, array<int, bool>> `file\tname` → the lines of the live declarations a library has inside blocks; outlives {@see reset}, for the next run */
    public static array $nested = [];
    /** The run stopped to add to {@see $nested}: no error, run again */
    public static bool $again = false;
    /** @var array<string, string> class, interface or enum of a library → the library ('' the one being compiled) */
    public static array $classes = [];
    /** @var array<string, bool> {@see $classes}, and those of the libraries the one being compiled uses */
    public static array $published = [];
    /** @var array<string, bool> {@see $classes} nothing can extend */
    public static array $finals = [];
    /** @var array<string, string> method body (`C__m`) → the name it is published by ({@see LibSource::bodyFn}) */
    public static array $bodies = [];
    /** @var array<string, string> a linking program: function or method (`C__m`) a library declares → its compiled body */
    public static array $forwards = [];
    /** @var array<string, string[]> the stdlib's own object: more `.sig` keys ({@see PrebuiltStdlib::demand}) */
    public static array $demand = [];
    /** @var array<string, bool> the functions that answer the crash tables of the linked libraries ({@see CrashTrace::library}) */
    public static array $crash = [];
    /** @var array<string, bool> methods (`C__m`) that ask for the called class: only their declarations say it ({@see LibSource::rebind}) */
    public static array $late = [];
    /** @var array<string, string> adapter → the class whose private and protected members its library function sees */
    public static array $scope = [];
    /**
     * What the libraries' code names of the program's data: `static` a static property's cell and its value class, `enum` an
     * enum's cases, `tref` the record of a typed property (`C::p`), `late` a static property its methods read as `static::$p`,
     * `global` a superglobal's cell and its representation.
     * @var array<string, bool>
     */
    public static array $uses = [];
    /** @var array<string, string> class → its slots as compiled: `property:offset:representation`, `&` before one a reference can be taken to */
    public static array $layouts = [];
    /** @var array<int, int> argument positions some closure of a library takes by reference → the fewest arguments it requires */
    public static array $refArgs = [];
    /** @var string[] a linking program: the libraries' class declarations, as source */
    private static array $declared = [];
    /** @var string[] the source file of each of {@see $declared} */
    private static array $files = [];
    /** @var array<string, bool> `C::p` of every property a constructor parameter of a library's class promotes */
    public static array $promoted = [];

    /**
     * What is otherwise chosen per program (reference cells, the box size, the trace entry, the exit marker, the ids of
     * closures and markers) takes its general form: a library and every program linking it must agree.
     */
    public static function general(): bool
    {
        return self::$building || self::$linked;
    }

    /** Does `$fn` return exactly what it declares: an adapter (the library was compiled for that), or what stands for the rest of the world? */
    public static function declared(string $fn): bool
    {
        return self::general() && (\str_starts_with($fn, self::PREFIX) || \str_contains($fn, LibSource::WORLD));
    }

    public static function reset(): void
    {
        self::$building = false;
        self::$linked = false;
        self::$roots = [];
        self::$own = [];
        self::$world = [];
        self::$names = [];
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
        self::$source = null;
        self::$classes = [];
        self::$published = [];
        self::$finals = [];
        self::$bodies = [];
        self::$forwards = [];
        self::$crash = [];
        self::$foreign = [];
        self::$requires = [];
        self::$linkedSigs = [];
        self::$late = [];
        self::$scope = [];
        self::$uses = [];
        self::$layouts = [];
        self::$refArgs = [];
        self::$declared = [];
        self::$files = [];
        self::$promoted = [];
        ClassTable::$open = false;
        // (what the last native front end took from the stdlib is not the next module's)
        StdlibSource::$internal = [];
        \Compile\Mir\Passes\LowerFromAst::$internalFns = [];
        Lower::$exitUsed = false;
    }

    /** @var array<string, string> function, method (`C__m`), class or compiled body of a library the one being compiled uses → that library */
    public static array $foreign = [];
    /** @var array<string, string> a library's `.sig` (its sha1) another was compiled against → both, as a message names them */
    private static array $requires = [];
    /** @var array<string, bool> {@see $requires} met: the sha1 of each linked library's `.sig` */
    private static array $linkedSigs = [];

    /**
     * The library being compiled uses library `$path` (`$json` its `.sig`): that one's declarations stand beside the source, as a
     * class of the stdlib does — its bodies are its own, every use goes through the program. '' or why it cannot.
     */
    public static function using(string $json, string $path): string
    {
        $nat = \Manticore\Sig::strListFromJson($json, 'native');
        if ($nat === null || $nat[0] !== self::target()) {
            return $path . ($nat === null ? ' holds no native object' : ' was built for ' . $nat[0]);
        }
        foreach (['declares', 'forwards', 'signatures'] as $key) {
            foreach (\Manticore\Sig::strListFromJson($json, $key) ?? [] as $s) {
                self::$foreign[\explode("\t", $s)[0]] = $path;
            }
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'declares') ?? [] as $s) {
            self::$published[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'declarations') ?? [] as $s) {
            self::$declared[] = $s;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'files') ?? [] as $s) {
            self::$files[] = $s;
        }
        self::$requires[\sha1($json)] = \basename($path);
        return '';
    }

    /** After the last {@see link}: '' or the library one of them was compiled against that the program lacks, or has another build of. */
    public static function missing(): string
    {
        foreach (self::$requires as $h => $who) {
            if (!isset(self::$linkedSigs[(string)$h])) {
                return $who . ', which this program does not link (or links another build of: build both again)';
            }
        }
        return '';
    }

    /** A function whose body belongs in the library's object: not the prelude's, the stdlib's, another library's or C's. */
    public static function owns(FunctionDef $fd): bool
    {
        return !isset(self::$foreign[$fd->name]) && !$fd->isPrelude && !$fd->isExtern && $fd->ffiSymbol === null && $fd->name !== '__main' && !self::internal($fd->name)
            && !\str_ends_with($fd->name, '__mc_defaults') && (isset(self::$bodies[\explode('$', $fd->name)[0]]) || !\str_starts_with($fd->name, '__mc_') || \str_starts_with($fd->name, '__mc_fuse_'))
            && !\str_contains($fd->name, LibSource::WORLD);
    }

    /** A function the front end took from the stdlib, for a library's compile: not one of the stdlib's own object, which php calls internal too. */
    public static function internal(string $name): bool
    {
        if (!StdlibSource::owns($name)) {
            return false;
        }
        $base = \explode('$', $name)[0];
        if (!PrebuiltStdlib::$building || isset(self::$bodies[$base])) {
            return !PrebuiltStdlib::$building;
        }
        for ($i = \strlen($base) > 1 ? \strpos($base, '__', 1) : false; $i !== false; $i = \strpos($base, '__', $i + 1)) {
            if (isset(self::$classes[\substr($base, 0, $i)])) {
                return false;
            }
        }
        return true;
    }

    /** Take the library's classes from its source: what the front end must see beside it ({@see LibSource::world}), '' for none. */
    public static function classes(LibSource $src): string
    {
        self::$source = $src;
        foreach ($src->classes as $c) {
            $n = $c->fqn();
            if ($c->kind === 'trait') {
                throw new \RuntimeException('it declares trait ' . $n . ': a native library cannot hold a trait');
            }
            if ($c->traits) {
                throw new \RuntimeException($n . ' uses a trait: a native library cannot hold a class that does');
            }
            self::$classes[$n] = '';
            self::$published[$n] = true;
            if ($c->final) {
                self::$finals[$n] = true;
            }
            foreach ($c->members as $m) {
                if ($m->kind === 'method' && !$m->bare) {
                    if ($m->type !== '') {
                        throw new \RuntimeException('method ' . $n . '::' . $m->name . '() returns by reference: a native library cannot hold one yet');
                    }
                    self::$bodies[$n . '__' . $m->name] = LibSource::bodyFn($n, $m->name);
                    if ($m->static && $m->lateBound) {
                        self::$late[$n . '__' . $m->name] = true;
                    }
                }
            }
        }
        foreach ($src->lateProps as $p => $_) {
            self::$uses["late\t" . (string)$p] = true;
        }
        foreach ($src->functions as $f) {
            if ($f->members[0]->type !== '') {
                throw new \RuntimeException('function ' . $f->fqn() . '() returns by reference: a native library cannot hold one yet');
            }
            self::$bodies[$f->fqn()] = LibSource::bodyFn('', $f->fqn());
        }
        return self::$classes === [] ? '' : $src->world();
    }

    /** Is `$name` a class's method, a function the front end makes for a class, or the like? */
    private static function ofClass(string $name, ClassTable $ct): bool
    {
        for ($i = \strlen($name) > 1 ? \strpos($name, '__', 1) : false; $i !== false; $i = \strpos($name, '__', $i + 1)) {
            $c = \substr($name, 0, $i);
            if ($ct->has($c) || $ct->isInterface($c)) {
                return true;
            }
        }
        return false;
    }

    /** Is `$name` published: a function of the library's own, or one of {@see $bodies}? (`$name` passed the checks of any export.) */
    public static function publishes(string $name): bool
    {
        if (isset(self::$bodies[$name])) {
            return true;
        }
        if (isset(self::$foreign[$name]) || \str_contains($name, '$') || \str_starts_with($name, '__mc_') || \str_contains($name, '__lsb') || \str_ends_with($name, '__mc_defaults') || \str_contains($name, LibSource::WORLD)) {
            return false;
        }
        for ($i = \strlen($name) > 1 ? \strpos($name, '__', 1) : false; $i !== false; $i = \strpos($name, '__', $i + 1)) {
            if (isset(self::$classes[\substr($name, 0, $i)]) || isset(self::$foreign[\substr($name, 0, $i)])) {
                return false;
            }
        }
        return true;
    }

    /** @var array<string, bool> the functions this library's object holds: the exports and what their bodies call of its own */
    public static array $own = [];

    /** @var array<string, bool> what a library's code may call by a name it spells: `f`, `s` and the name ({@see LowerImports::noteNames}); `*`: a name it computes, `>`: a method it does */
    public static array $names = [];

    /** @var array<string, \Compile\Mir\Type> what the methods {@see LibSource::world} imagines return */
    public static array $world = [];

    /** Fill {@see $own} and {@see $world} (a stdlib or prelude body reaches only its like, which are not the library's). @param FunctionDef[] $fns */
    public static function reach(array $fns, Module $m, ClassTable $ct): void
    {
        foreach ($m->functions as $fd) {
            if (\str_contains($fd->name, LibSource::WORLD)) {
                self::$world[$fd->name] = $fd->returnType;
            }
        }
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
            if ($fd === null || isset(self::$own[$name]) || !self::owns($fd) || (!isset(self::$bodies[$name]) && self::ofClass($name, $ct))) {
                continue;
            }
            self::$own[$name] = true;
            /** @var \Compile\Mir\Node[] $st */
            $st = [$fd->body];
            while ($st !== []) {
                $n = \array_pop($st);
                if ($n instanceof \Compile\Mir\Call) {
                    $work[] = $n->function;
                } elseif ($n instanceof \Compile\Mir\Closure_) {
                    $work[] = '__closure_' . (string)$n->id;
                    $work[] = '__closure_' . (string)$n->id . '$t';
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
            $c = \ltrim((string)$c, '\\');
            if (!isset(StdlibSource::$internal['c:' . \strtolower($c)]) && !isset(self::$classes[$c]) && !isset(self::$foreign[$c]) && !\str_contains($c, LibSource::WORLD)) {
                throw new \RuntimeException('it declares ' . $c . ' inside a function or a condition: a native library cannot hold such a class yet');
            }
            $cd = $m->classes[$c] ?? null;
            if (isset(self::$classes[$c]) && (isset($m->typeDefs[$c]) || ($cd !== null && $cd->typeParams !== []))) {
                throw new \RuntimeException('it declares ' . $c . ', '
                    . (isset($m->typeDefs[$c]) ? 'a #[TypeDef]' : 'a generic class') . ': a native library cannot hold one');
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

    /**
     * The bare `array` parameters of what a library exports, before anything is inferred: arrays of cells, as the program will
     * pass them. Left open, the body's own stores would type them (`$a = [1]` into an `array &$a`).
     */
    public static function openParams(Module $m): void
    {
        foreach (self::$building ? $m->functions : [] as $fd) {
            if (!self::owns($fd) || !\Manticore\Sig::isExported($m, $fd)) {
                continue;
            }
            foreach ($fd->params as $p) {
                if ($p->arrayHinted && !$p->variadic && !$p->nullHinted && !($p->default instanceof \Compile\Mir\NullConst) && $p->type->kind === Type::KIND_UNKNOWN) {
                    $p->type = Type::assoc(Type::cell(), Type::cell());
                }
            }
        }
    }

    /**
     * An array property of a library's class that a class of the program declares again is one slot, which the library's code
     * reads by the element type it was compiled with: the program's class takes that one, before anything is inferred.
     */
    public static function redeclaredArrays(Module $m): void
    {
        foreach (self::$linked ? $m->classes : [] as $n => $cd) {
            foreach (isset(self::$classes[(string)$n]) ? [] : $cd->propertyNames as $p) {
                $meta = $cd->propertyMeta[$p] ?? null;
                if ($meta === null || $meta->isStatic || $meta->visibility === 'private' || \strtolower($meta->typeHint) !== 'array') {
                    continue;
                }
                for ($a = $cd->parent; $a !== '' && isset($m->classes[$a]) && !isset(self::$classes[$a]); $a = $m->classes[$a]->parent) {
                }
                $t = $a !== '' && isset($m->classes[$a]) ? ($m->classes[$a]->propertyTypes[$p] ?? null) : null;
                // (a private one is a slot of its own)
                if ($t !== null && ($m->classes[$a]->propertyMeta[$p]->visibility ?? '') !== 'private' && $t->isArray() && ($t->element->kind ?? Type::KIND_UNKNOWN) !== Type::KIND_UNKNOWN) {
                    $cd->propertyTypes[$p] = $t;
                }
            }
        }
    }

    /** The linked functions that return an object of one of several classes: no declaration spells that as the bare object it is. */
    public static function unionReturns(Module $m): void
    {
        foreach (self::$from === [] ? [] : $m->functions as $fd) {
            $ret = isset(self::$from[$fd->name]) ? \substr(self::$abi[$fd->name], (int)\strrpos(self::$abi[$fd->name], '): ') + 3) : '';
            if (!\str_contains($ret, '|') || !\str_starts_with($ret, 'object ')) {
                continue;
            }
            /** @var Type[] $arms */
            $arms = [];
            foreach (\explode('|', $ret) as $a) {
                $arms[] = Type::obj(\substr($a, \strlen('object ')));
            }
            $fd->returnType = Type::union($arms);
        }
    }

    /** The adapter for `$rec`, noted as an import; `$scope`: the class it acts in. @param string[] $rec */
    public static function import(array $rec, string $scope = ''): string
    {
        $rec[0] .= $scope === '' ? '' : '@' . $scope;
        if (\str_contains(\implode(' ', $rec), LibSource::WORLD)) {
            throw new \RuntimeException('function ' . ClassTable::$in . ': a native library cannot hold what depends on the classes extending its own');
        }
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
            return '\\' . \ltrim((string)$t->class, '\\');
        }
        if ($k === Type::KIND_STRING) {
            return '?string';
        }
        if ($k === Type::KIND_OBJ && ($t->class ?? '') !== '') {
            return ($t->class === 'Ffi\\Ptr' ? '\\' : '?\\') . LibSource::real((string)$t->class);
        }
        $h = $k === Type::KIND_NULL ? 'mixed' : \Manticore\Sig::encodeType($t);
        if ($h === 'closure') {
            // (a closure is a cell natively)
            return 'mixed';
        }
        if ($h === '') {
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
            return 'object ' . LibSource::real((string)$t->class);
        }
        if ($k === Type::KIND_UNION) {
            /** @var string[] $arms */
            $arms = [];
            foreach ($t->atoms ?? [] as $a) {
                $arms[] = self::repr($a);
            }
            \sort($arms);
            return \implode('|', $arms);
        }
        return $k === Type::KIND_CELL || $k === Type::KIND_CLOSURE ? 'mixed' : $k;
    }

    /** Array type `$t` of a slot that is raw until bound, as a library and its programs agree on it: unknown elements are cells. */
    public static function rawArray(Type $t): Type
    {
        return self::repr($t) === '[mixed]' || ($t->element->kind ?? Type::KIND_UNKNOWN) === Type::KIND_UNKNOWN ? Type::vec(Type::cell()) : $t;
    }

    /** The representation of a property's slot. */
    public static function slotRepr(Type $t): string
    {
        return self::repr($t);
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

    /** The positions at which linked library function `$fn` keeps the reference it is given. @return int[] */
    public static function kept(string $fn): array
    {
        $out = [];
        $abi = self::$abi[$fn] ?? '';
        // (no type of a signature holds a comma: {@see repr})
        foreach ($abi === '' ? [] : \explode(', ', \substr($abi, 1, (int)\strpos($abi, ')') - 1)) as $i => $p) {
            if (\str_starts_with($p, '&kept ')) {
                $out[] = $i;
            }
        }
        return $out;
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
        // (a helper calls stdlib functions: by the names the program knows)
        $bodies = self::$bodies;
        self::$bodies = [];
        $h = \hash_init('sha1');
        \hash_update($h, (string)\Compile\MemoryAbi::VERSION);
        foreach ($rt->functions($roots) as $f) {
            \hash_update($h, $f->symbol . "\n" . PartCache::encodeLir($f) . "\n");
        }
        CrashTrace::$on = $trace;
        self::$bodies = $bodies;
        return \hash_final($h);
    }

    /** The keys a native library adds to its `.sig` object ({@see \Manticore\Sig}): `,"backend":…`. */
    public static function sigKeys(): string
    {
        $std = PrebuiltStdlib::$building;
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
        /** @var string[] $slots */
        $slots = [];
        foreach (self::$layouts as $n => $s) {
            $slots[] = (string)$n . "\t" . $s;
        }
        /** @var string[] $refs */
        $refs = [];
        foreach (self::$refArgs as $i => $n) {
            $refs[] = (string)$i . "\t" . (string)$n;
        }
        /** @var string[] $names */
        $names = [];
        foreach (self::$classes as $n => $_) {
            $names[] = (string)$n;
        }
        /** @var string[] $fwd */
        $fwd = [];
        foreach (self::$roots as $n) {
            if (isset(self::$bodies[$n])) {
                $fwd[] = $n . "\t" . self::$bodies[$n];
            }
        }
        /** @var string[] $req */
        $req = [];
        foreach (self::$requires as $h => $n) {
            $req[] = (string)$h . "\t" . $n;
        }
        $rt = self::names(self::$rt);
        return \Manticore\Sig::stringLists(($std ? self::$demand : []) + ['native' => [self::target(), self::nabi($rt)], 'imports' => $imports, 'rt' => $rt,
            'raises' => self::names(self::$raises), 'needs' => self::names(self::$needs), 'calls' => self::names(self::$calls), 'signatures' => $abi,
            'declares' => $names, 'declarations' => self::$declared, 'slots' => $slots, 'uses' => self::names(self::$uses), 'refargs' => $refs,
            'names' => self::names(self::$names), 'forwards' => $fwd, 'crash' => self::names(self::$crash), 'requires' => $req, 'files' => self::$files, 'promoted' => self::names(self::$promoted)]);
    }

    /** Write the library's declarations as its `.sig` publishes them, slots typed as the front end typed them. */
    public static function declare(Module $m): void
    {
        $std = PrebuiltStdlib::$building;
        PrebuiltStdlib::$units = [];
        self::$declared = [];
        self::$files = [];
        /** @var array<string, bool> $binding */
        $binding = [];
        /** @var array<string, bool> $void */
        $void = [];
        foreach ($m->functions as $fd) {
            if (isset(self::$bodies[$fd->name]) && (\in_array($fd->returnType->kind, [Type::KIND_VOID, Type::KIND_NULL], true)
                || ($fd->returnType->kind === Type::KIND_UNKNOWN && !$fd->returnArrayHinted))) {
                $void[$fd->name] = true;
            }
            if ($fd->ffiSymbol !== null) {
                $binding[$fd->name] = true;
            }
        }
        foreach (self::$source === null ? [] : self::$source->functions as $f) {
            $n = $f->fqn();
            if (isset($binding[$n]) || \in_array($n, self::$roots, true)) {
                if ($std) {
                    if (!isset($binding[$n])) {
                        PrebuiltStdlib::$units[] = 'f:' . \strtolower($n) . "\t" . LibSource::forward($f, false, isset($void[$n]), true);
                    }
                    continue;
                }
                self::$declared[] = LibSource::forward($f, isset($binding[$n]), isset($void[$n]));
                self::$files[] = self::$source->path($f->file);
            }
        }
        foreach (self::$source === null ? [] : self::$source->classes as $c) {
            /** @var array<string, string> $types */
            $types = [];
            $cd = $m->classes[$c->fqn()] ?? null;
            foreach ($cd === null ? [] : $cd->propertyTypes as $p => $t) {
                $was = $m->refRetypedProps[$c->fqn() . '::' . $p] ?? null;
                if ($was !== null && $was->isArray()) {
                    $t = self::rawArray($was);
                }
                if ($t->isArray() || ($cd->propertyMeta[$p]->typeHint ?? '') === '') {
                    $types[(string)$p] = $t->kind === Type::KIND_UNKNOWN || $t->kind === Type::KIND_NULL ? 'mixed' : \Manticore\Sig::encodeType($t);
                }
            }
            foreach ($cd === null ? [] : $cd->staticPropNames as $i => $p) {
                $t = $cd->staticPropTypes[$i] ?? null;
                if ($t !== null && $t->isArray()) {
                    $types[$p] = \Manticore\Sig::encodeType($t);
                }
            }
            foreach ($c->members as $p) {
                if ($p->promoted !== '') {
                    self::$promoted[$c->fqn() . '::' . $p->name] = true;
                }
            }
            if ($std) {
                PrebuiltStdlib::$units[] = 'c:' . \strtolower($c->fqn()) . "\t" . LibSource::declaration($c, $types, $void, true);
                continue;
            }
            self::$declared[] = LibSource::declaration($c, $types, $void);
            self::$files[] = self::$source->path($c->file);
        }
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
        self::$linkedSigs[\sha1($json)] = true;
        foreach (\Manticore\Sig::strListFromJson($json, 'requires') ?? [] as $s) {
            $f = \explode("\t", $s);
            self::$requires[$f[0]] = $path . ' was compiled against ' . $f[1];
        }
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
        foreach (\Manticore\Sig::strListFromJson($json, 'declares') ?? [] as $s) {
            if (isset(self::$classes[$s])) {
                return 'class ' . $s . ' is in both ' . self::$classes[$s] . ' and ' . $path;
            }
            self::$classes[$s] = $path;
            self::$published[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'declarations') ?? [] as $s) {
            self::$declared[] = $s;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'forwards') ?? [] as $s) {
            $f = \explode("\t", $s);
            self::$forwards[$f[0]] = $f[1];
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'crash') ?? [] as $s) {
            self::$crash[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'files') ?? [] as $s) {
            self::$files[] = $s;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'promoted') ?? [] as $s) {
            self::$promoted[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'slots') ?? [] as $s) {
            $cut = (int)\strpos($s, "\t");
            self::$layouts[\substr($s, 0, $cut)] = \substr($s, $cut + 1);
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'uses') ?? [] as $s) {
            self::$uses[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'names') ?? [] as $s) {
            self::$names[$s] = true;
        }
        foreach (\Manticore\Sig::strListFromJson($json, 'refargs') ?? [] as $s) {
            $f = \explode("\t", $s);
            self::$refArgs[(int)$f[0]] = \min(self::$refArgs[(int)$f[0]] ?? \PHP_INT_MAX, (int)$f[1]);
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

    /** Library `$path` was built against a runtime with hash `$nabi`, over helpers `$rt`. @param string[] $rt */
    public static function expect(string $path, string $nabi, array $rt): void
    {
        self::$nabi[$path] = [$nabi, $rt];
    }

    /** The program may call `$body` of library `$path`, the compiled function (method: `C__m`) `$fn`. */
    public static function linked(string $fn, string $body, string $abi, string $path): void
    {
        self::$abi[$body] = $abi;
        self::$from[$body] = $path;
        self::$leaving[Lower::symbol($body)] = true;
        self::$forwards[$fn] = $body;
    }

    /** The libraries' declarations, each a source unit of the program. @return string[] */
    public static function declarations(): array
    {
        return self::$declared;
    }

    /** The source files of {@see declarations}. @return string[] */
    public static function files(): array
    {
        return self::$files;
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
        foreach (self::$uses as $u => $_) {
            // a superglobal exists where the source names it
            $f = \explode("\t", (string)$u);
            if ($f[0] === 'global') {
                $n = self::PREFIX . \substr($f[1], 3);
                self::$roots[] = $n;
                $out .= 'function ' . $n . '(): mixed { return $' . \substr($f[1], 3) . "; }\n";
            }
        }
        foreach (self::$declared as $d) {
            if (\str_contains($d, '\\__mc_lsb(')) {
                $out .= LibSource::LSB . "\n";
                break;
            }
        }
        if (self::$names !== []) {
            // the literals, where the program's own would stand: what they name gets the entry a dynamic call takes
            $f = '';
            $s = '';
            foreach (self::names(self::$names) as $n) {
                $lit = $n === '*' || $n === '>' ? '' : \var_export(\substr($n, 2), true);
                $f .= $n[0] === 'f' ? $lit . ', ' : '';
                $s .= $n[0] === 's' ? ' . ' . $lit : '';
            }
            self::$roots[] = self::PREFIX . 'names';
            $out .= 'function ' . self::PREFIX . 'names(mixed ...$a): mixed { ' . self::PREFIX . 'names(' . $f . '$a[0]' . $s
                . (isset(self::$names['*']) ? ', [$a[0], $a[1]]' : '') . '); ' . (isset(self::$names['>']) ? '$a[0]->{$a[1]}($a[2]); ' : '') . "return null; }\n";
        }
        return $out === '' ? '' : "<?php\n" . $out;
    }

    /** @param string[] $rec */
    public static function adapter(string $name, array $rec): string
    {
        $kind = $rec[0];
        $cut = \strpos($kind, '@');
        if ($cut !== false) {
            self::$scope[$name] = \substr($kind, $cut + 1);
            $kind = \substr($kind, 0, $cut);
        }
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
            's', 'p' => '\\' . $target . '(' . $args . ')',
            'i' => $target === '' ? '\\is_object($a0)' : '$a0 instanceof \\' . \str_replace('|', ' || $a0 instanceof \\', $target),
            'g' => '$a0[$a1]',
            'x' => 'isset($a0[$a1])',
            'u' => 'unset($a0[$a1])',
            'o' => \count($rec) === 6 ? '$a0[$a1] = $a2' : '$a0[] = $a1',
            'c' => '\\count($a0)',
            'pg' => '$a0->' . $target,
            'pq' => '$a0->' . $target . ' ?? null',
            'ps' => '$a0->' . $target . ' = $a1',
            'px' => 'isset($a0->' . $target . ')',
            'pu' => 'unset($a0->' . $target . ')',
            // (an element write: the target spells the levels and the value)
            'pe' => '$a0->' . $target,
            // named at run time
            'dg' => '$a0->{$a1}',
            'dq' => '$a0->{$a1} ?? null',
            'ds' => '$a0->{$a1} = $a2',
            'dx' => 'isset($a0->{$a1})',
            'du' => 'unset($a0->{$a1})',
            'nd' => 'new $a0(' . $tail . ')',
            'nds' => 'new $a0(...' . $tail . ')',
            'k' => 'clone $a0',
            'a' => '(array)$a0',
            'ob' => '(object)$a0',
            // (what `foreach` over an object drives)
            'it' => '\\is_object($a0) ? ($a0 instanceof \\Traversable ? $a0 : new \\ArrayIterator(\\get_object_vars($a0))) : null',
            default => throw new \LogicException('native library: unknown import kind ' . $kind),
        };
        // (`$x::$p` of a library: a property named `::p`)
        $e = \str_replace('$a0->::', '$a0::$', $e);
        $rh = ': void';
        if (\str_ends_with($ret, ']') || \str_ends_with($ret, '>')) {
            $doc .= ' @return ' . $ret;
            $rh = ': array';
        } elseif ($value) {
            $rh = ': ' . $ret;
        }
        if ($kind === 'it') {
            return 'function ' . $name . '(mixed $a0)' . $rh . ' { $i = ' . $e . '; while ($i instanceof \\IteratorAggregate) { $i = $i->getIterator(); } return $i; }' . "\n";
        }
        return ($doc === '' ? '' : '/**' . $doc . " */\n") . 'function ' . $name . '(' . \implode(', ', $sig) . ')' . $rh . ' { ' . ($value ? 'return ' : '') . $e . "; }\n";
    }

    /** A library's call of `$m` on a mixed value passed its arguments by value: refuses a class whose `$m` takes one by reference. */
    private static function checkRefs(Module $m): void
    {
        /** @var array<string, string[]> $calls method, in lower case → the parameter hints a library calls it with */
        $calls = [];
        foreach (self::$imports as $rec) {
            if (\explode('@', $rec[0])[0] === 'm' && $rec[3] === 'mixed') {
                foreach (\array_slice($rec, 4) as $i => $h) {
                    if (!\str_starts_with($h, '&')) {
                        $calls[\strtolower($rec[1]) . "\t" . (string)$i] = $rec;
                    }
                }
            }
        }
        foreach ($calls === [] ? [] : $m->functions as $fd) {
            $cut = \strrpos($fd->name, '__');
            if ($cut === false || $cut === 0 || ($fd->params[0]->name ?? '') !== 'this' || !isset($m->classes[\substr($fd->name, 0, $cut)])) {
                continue;
            }
            foreach ($fd->params as $i => $p) {
                if ($p->byRef && isset($calls[\strtolower(\substr($fd->name, $cut + 2)) . "\t" . (string)($i - 1)])) {
                    throw new \RuntimeException('a library calls ->' . \substr($fd->name, $cut + 2) . '() on a mixed value with $' . $p->name . ' by value, '
                        . \substr($fd->name, 0, $cut) . '::' . \substr($fd->name, $cut + 2) . '() of this program takes it by reference: declare the class in the library\'s signature');
                }
            }
        }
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
        self::checkRefs($m);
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
