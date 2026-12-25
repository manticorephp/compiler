<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\Block;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Spread_;
use Compile\Mir\BoolConst;
use Compile\Mir\MethodCall_;
use Compile\Mir\NewObj;
use Compile\Mir\Clone_;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StaticCall_;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Continue_;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FloatConst;
use Compile\Mir\FunctionDef;
use Compile\Mir\FunctionTextSink;
use Compile\Mir\IncDec;
use Compile\Mir\StaticProp_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RuntimeFeatures;
use Compile\Mir\StringPool;
use Compile\Mir\SsaBuilder;
use Compile\Mir\GeneratorContext;
use Compile\Mir\ControlFlow;
use Compile\Mir\FunctionEmitFrame;
use Compile\Mir\FunctionSignatures;
use Compile\Mir\ArenaContext;
use Compile\Mir\LocalSlots;
use Compile\Mir\RuntimeLibrary;
use Compile\Mir\EmitVisitor;
use Compile\Mir\BitOp;
use Compile\Mir\BitNot_;
use Compile\Mir\MemoryOp_;
use Compile\Mir\Yield_;
use Compile\Mir\Goto_;
use Compile\Mir\Label_;
use Compile\Mir\RefBind_;
use Compile\Mir\RefAddr_;
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\NullConst;
use Compile\Mir\Pass;
use Compile\Mir\Return_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\Foreach_;
use Compile\Mir\For_;
use Compile\Mir\DoWhile_;
use Compile\Mir\While_;
use Compile\Runtime\BareHost;
use Compile\Runtime\UnifiedArrayRuntime;
use Codegen\Llvm\Module as LlvmModule;

/**
 * Module-level emission: the preamble, the function bodies, `@main`, enum
 * tables, the uncaught-exception handler, and the fixed runtime helper text.
 *
 * A trait on the one {@see EmitLlvm} host — the split is by concern, so a reader
 * opens the file for the thing they are looking at instead of scrolling one
 * 8k-line class. State stays on the host and its collaborators.
 */
trait EmitLlvmModule
{
    private function emitPreamble(): string
    {
        // Settle the rc-runtime flags for every droppable PROPERTY type
        // before any helper is emitted, so drop_dispatch can release vec /
        // assoc props (not just obj / string). Without this a class with an
        // `array`/assoc prop leaks the buffer + its elements on free.
        $this->scanDropFlags();
        // The unified PhpArray release helpers always drop hashed string keys
        // (→ __mir_rc_release_str) and the _obj variant drops obj values
        // (→ __mir_rc_release); force both — the unified runtime always emits.
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        // `__mir_str_reclaim` periodically asks macOS malloc to return empty
        // zone pages. Register this before the declaration snapshot below;
        // runtime body emitters run later and are deliberately too late here.
        if (\Manticore\is_darwin()) {
            $this->libcExtra['malloc_default_zone'] =
                'declare ptr @malloc_default_zone()';
            $this->libcExtra['malloc_zone_pressure_relief'] =
                'declare i64 @malloc_zone_pressure_relief(ptr, i64)';
        }
        // Settle the output funnel's own demand BEFORE anything below reads a
        // flag. @__mir_out_write calls @manticore_stdout(), whose shim is gated
        // by needsStdStreams a hundred lines down; @__mir_out_int uses the
        // int_len/int_fmt pair; @__mir_out_float the PHP float formatter and the
        // string rc. Deriving it here rather than at the emit site keeps the
        // funnel's body identical in every module — it must be, since the linker
        // keeps one copy across user.o and stdlib.o.
        // The tagged-echo helper renders every arm through the funnel.
        if ($this->rt->needsTaggedEcho) { $this->rt->needsOutBuf = true; }
        if ($this->rt->needsOutBuf) {
            $this->rt->needsStdStreams = true;
            $this->rt->needsFloatStr = true;
            // @__mir_out_note times its drain off the monotonic clock.
            $this->rt->needsClock = true;
            // Routed through libcExtra, not libcDecls, so the FFI binding check
            // ({@see EmitLlvmCalls}) sees them: `Runtime\Libc\fwrite` declares
            // this same C symbol, and two spellings of one symbol is precisely
            // what that check exists to catch.
            $this->libcExtra['fwrite'] = 'declare i64 @fwrite(ptr, i64, i64, ptr)';
            $this->libcExtra['fflush'] = 'declare i32 @fflush(ptr)';
            // The broken-stdout check ({@see EmitLlvmRuntime::outRuntime}).
            $this->libcExtra['ferror'] = 'declare i32 @ferror(ptr)';
            $this->libcExtra['exit'] = 'declare void @exit(i32)';
        }
        // The destructor registry's libc demand (see dtorRegRuntime).
        $this->libcExtra['calloc'] = 'declare ptr @calloc(i64, i64)';
        $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
        $this->libcExtra['free'] = 'declare void @free(ptr)';
        $this->libcExtra['qsort'] = 'declare void @qsort(ptr, i64, i64, ptr)';
        // The offload worker's libc demand. Same spellings as the Runtime\Libc
        // bindings of these symbols — the FFI binding check compares them.
        if ($this->rt->needsPool) {
            $this->libcExtra['read'] = 'declare i64 @read(i32, ptr, i64)';
            $this->libcExtra['write'] = 'declare i64 @write(i32, ptr, i64)';
            $this->libcExtra['free'] = 'declare void @free(ptr)';
            $this->libcExtra['malloc'] = 'declare ptr @malloc(i64)';
            $this->libcExtra['fopen'] = 'declare ptr @fopen(ptr, ptr)';
            $this->libcExtra['fread'] = 'declare i64 @fread(ptr, i64, i64, ptr)';
            $this->libcExtra['fwrite'] = 'declare i64 @fwrite(ptr, i64, i64, ptr)';
            $this->libcExtra['fflush'] = 'declare i32 @fflush(ptr)';
            $this->libcExtra['fclose'] = 'declare i32 @fclose(ptr)';
            $this->libcExtra['fsync'] = 'declare i32 @fsync(i32)';
            $this->libcExtra['stat'] = 'declare i32 @stat(ptr, ptr)';
            $this->libcExtra['lstat'] = 'declare i32 @lstat(ptr, ptr)';
            $this->libcExtra['opendir'] = 'declare ptr @opendir(ptr)';
            $this->libcExtra['readdir'] = 'declare ptr @readdir(ptr)';
            $this->libcExtra['closedir'] = 'declare i32 @closedir(ptr)';
            $this->libcExtra['strlen'] = 'declare i64 @strlen(ptr)';
            $this->libcExtra['memcpy'] = 'declare ptr @memcpy(ptr, ptr, i64)';
            $this->libcExtra['realloc'] = 'declare ptr @realloc(ptr, i64)';
            $this->libcExtra['unlink'] = 'declare i32 @unlink(ptr)';
            $this->libcExtra['rename'] = 'declare i32 @rename(ptr, ptr)';
            $this->libcExtra['mkdir'] = 'declare i32 @mkdir(ptr, i32)';
            $this->libcExtra['rmdir'] = 'declare i32 @rmdir(ptr)';
            $this->libcExtra['open'] = 'declare i32 @open(ptr, i32, ...)';
            $this->libcExtra['getaddrinfo'] = 'declare i32 @getaddrinfo(ptr, ptr, ptr, ptr)';
            $this->libcExtra['sigfillset'] = 'declare i32 @sigfillset(ptr)';
            $this->libcExtra['pthread_sigmask'] = 'declare i32 @pthread_sigmask(i32, ptr, ptr)';
            $this->libcExtra['pthread_attr_init'] = 'declare i32 @pthread_attr_init(ptr)';
            $this->libcExtra['pthread_attr_setstacksize'] = 'declare i32 @pthread_attr_setstacksize(ptr, i64)';
            $this->libcExtra['pthread_attr_setdetachstate'] = 'declare i32 @pthread_attr_setdetachstate(ptr, i32)';
            $this->libcExtra['pthread_create'] = 'declare i32 @pthread_create(ptr, ptr, ptr, ptr)';
            $this->libcExtra['pthread_attr_destroy'] = 'declare i32 @pthread_attr_destroy(ptr)';
            $this->libcExtra['__error'] = 'declare extern_weak ptr @__error()';
            $this->libcExtra['__errno_location'] = 'declare extern_weak ptr @__errno_location()';
            $this->weakSyms['__error'] = true;
            $this->weakSyms['__errno_location'] = true;
        }
        $out  = "; ModuleID = 'mir'\n";
        $out .= "source_filename = \"mir\"\n\n";
        $out .= "@.fmt.d = private unnamed_addr constant [5 x i8] c\"%lld\\00\", align 1\n";
        $out .= "@.fmt.g = private unnamed_addr constant [3 x i8] c\"%g\\00\", align 1\n";
        $out .= "@.fmt.s = private unnamed_addr constant [3 x i8] c\"%s\\00\", align 1\n";
        // A valid empty C-string — a null `?string` (ptr 0) maps to this for
        // echo / concat so they print "" instead of dereferencing 0.
        // Headered empty sentinel (cap0/len0/rc-1, immortal): data ptr is +24.
        // Reachable by __mir_strlen (emitPtrArg maps a null string here), so it
        // must carry a valid len. Use {@see strSymBytes} for the data pointer.
        $out .= "@.cstr.empty = private unnamed_addr constant { i64, i64, i64, i64, [1 x i8] } { i64 "
            . (string)\Compile\MemoryAbi::stringHeaderWord('') . ", i64 0, i64 0, i64 -1, [1 x i8] c\"\\00\" }, align 8\n";
        // Immortal empty-array singleton: an 8-byte ARRAY_TAG_MAGIC sentinel
        // followed by the 56-byte packed header (len0/cap0/next0/rc=1<<62/flags0/
        // nbuckets0/buckets-null). WRITABLE `global` (not `constant`): array
        // retain/release store rc±1 unconditionally, so a .rodata singleton would
        // segfault on the first bump. `linkonce_odr` coalesces user.o + stdlib.o
        // to one symbol. Data ptr = base+8 ({@see emptyArraySingletonPtr}).
        if (\Compile\Debug::$emptyArraySingleton) {
            $out .= "@__mir_empty_array = linkonce_odr global { i64, i64, i64, i64, i64, i64, i64, ptr } { i64 "
                . (string)\Compile\MemoryAbi::ARRAY_TAG_MAGIC . ", i64 0, i64 0, i64 0, i64 "
                . (string)\Compile\MemoryAbi::IMMORTAL_ARRAY_RC . ", i64 0, i64 0, ptr null }, align 8\n";
        }
        $out .= "@.fmt.pg = private unnamed_addr constant [6 x i8] c\"%.14G\\00\", align 1\n";
        $out .= "@.fmt.x = private unnamed_addr constant [5 x i8] c\"%llx\\00\", align 1\n";
        // var_dump of a typed float: shortest round-trip (`%.*g` probed) wrapped
        // in `float(...)`.
        $out .= "@.fmt.vdfloat = private unnamed_addr constant [11 x i8] c\"float(%s)\\0A\\00\", align 1\n";
        $out .= "@.fmt.starg = private unnamed_addr constant [5 x i8] c\"%.*g\\00\", align 1\n";
        $out .= "@.fmt.f0 = private unnamed_addr constant [5 x i8] c\"%.0f\\00\", align 1\n";
        $out .= "@.fmt.p15 = private unnamed_addr constant [6 x i8] c\"%.15g\\00\", align 1\n";
        // Bool echo: `printf("%.*s", b?1:0, "1")` → "1" / "" (PHP echo bool).
        $out .= "@.fmt.ds = private unnamed_addr constant [5 x i8] c\"%.*s\\00\", align 1\n";
        $out .= "@.str.one = private unnamed_addr constant [2 x i8] c\"1\\00\", align 1\n";
        // Module global cells (static props / static locals / `global`).
        // Compute initialisers FIRST so any string defaults intern into
        // the pool before it's rendered below.
        $globalCells = '';
        $gi = 0;
        foreach ($this->globalNames as $gname) {
            $def = $this->globalDefaults[$gi];
            // A prelude class's static prop is defined by EVERY module (the
            // prelude is compiled into each), so external linkage is
            // `ld: duplicate symbols` for any program linking stdlib.o — and if
            // it did link, two copies would be two independent counters. Same
            // treatment as every other shared mutable global here
            // ({@see Module::$globalIsPrelude}).
            // An IMPORTED class's static prop is defined by the library's own
            // `.o` — declare it. Not `linkonce_odr`: a class has ONE static
            // slot, and coalescing two definitions with different initialisers
            // silently picks one.
            if ($this->globalIsExtern[$gi] ?? false) {
                $gi = $gi + 1;
                $globalCells .= $gname . " = external global i64\n";
                continue;
            }
            $linkage = ($this->globalIsPrelude[$gi] ?? false) ? 'linkonce_odr ' : '';
            $gi = $gi + 1;
            $globalCells .= $gname . ' = ' . $linkage . 'global i64 ' . $this->globalInit($def) . "\n";
        }
        // Intern the function-name table BEFORE the pool renders, for the same
        // reason the global initialisers are computed above it: a name interned
        // after the pool has been written gets no @.str.N definition at all.
        $fnNamesRows = '';
        $fnNamesCount = 0;
        if ($this->rt->needsFnExists) {
            // Sorted by strcmp order: `__mir_fn_exists` binary-searches the table.
            $sortedFnNames = $this->knownFnNames;
            \usort($sortedFnNames, fn (string $x, string $y): int => \strcmp($x, $y));
            foreach ($sortedFnNames as $fname) {
                if ($fnNamesCount > 0) { $fnNamesRows .= ', '; }
                $fnNamesRows .= 'ptr ' . $this->litStr($fname);
                $fnNamesCount = $fnNamesCount + 1;
            }
        }
        // The (class, method) table, same interning deadline. Two PARALLEL rows
        // rather than one "Class::method" row: the caller holds the two names
        // separately and joining them at runtime would mean allocating a string
        // per call just to compare it.
        $mxClsRows = '';
        $mxMthRows = '';
        $mxCount = 0;
        if ($this->rt->needsMethodExists) {
            /** @var string[][] $mxPairs */
            $mxPairs = [];
            foreach ($this->reflMethodOwners() as $owner) {
                $disp = $this->displayClassName($owner);
                foreach ($this->reflAllMethods($owner) as $m) { $mxPairs[] = [$disp, (string)$m]; }
                if ($owner === 'Closure') {
                    $mxPairs[] = [$disp, '__invoke'];
                    $mxPairs[] = [$disp, '__construct'];
                }
            }
            $mxCount = $this->memberRowsSorted($mxPairs, true, $mxClsRows, $mxMthRows);
        }
        // get_class_methods($runtimeName): classes sorted by lower-cased name; per class the
        // [start, count) slice of one flat method-name pointer table, in declaration order.
        $gcmCls = '';
        $gcmStart = '';
        $gcmCnt = '';
        $gcmMem = '';
        $gcmCount = 0;
        $gcmTotal = 0;
        if ($this->rt->needsClassMethods) {
            $gcmKeys = [];
            foreach ($this->reflMethodOwners() as $owner) {
                $gcmKeys[] = [\strtolower($this->displayClassName($owner)), $owner];
            }
            \usort($gcmKeys, fn (array $x, array $y): int => \strcmp($x[0], $y[0]));
            foreach ($gcmKeys as $k) {
                $ms = $this->reflAllMethods($k[1]);
                $sep = $gcmCount > 0 ? ', ' : '';
                $gcmCls .= $sep . 'ptr ' . $this->litStr($this->displayClassName($k[1]));
                $gcmStart .= $sep . 'i64 ' . (string)$gcmTotal;
                $gcmCnt .= $sep . 'i64 ' . (string)\count($ms);
                foreach ($ms as $m) {
                    $gcmMem .= ($gcmTotal > 0 ? ', ' : '') . 'ptr ' . $this->litStr((string)$m);
                    $gcmTotal = $gcmTotal + 1;
                }
                $gcmCount = $gcmCount + 1;
            }
        }
        // The (class, ancestor) pairs `is_a` needs when BOTH names are runtime
        // strings. One row per is-a edge INCLUDING the class itself, so the
        // scan answers php's non-strict is_a directly.
        $isaSubRows = '';
        $isaAncRows = '';
        $isaCount = 0;
        if ($this->rt->needsClassIsa) {
            /** @var string[][] $isaPairs */
            $isaPairs = [];
            foreach ($this->classes as $cd) {
                $sub = $this->displayClassName($cd->name);
                foreach ($this->classes as $cd2) {
                    if (!$this->classIsA($cd->name, $cd2->name)) { continue; }
                    $isaPairs[] = [$sub, $this->displayClassName($cd2->name)];
                }
                // An interface is no ClassDef here, yet it is the usual target
                // (`is_subclass_of($class, ServiceSubscriberInterface::class)`).
                foreach ($this->interfaceNames as $iname => $unused) {
                    if (isset($this->classes[$iname]) || !$this->classIsA($cd->name, (string)$iname)) { continue; }
                    $isaPairs[] = [$sub, $this->displayClassName((string)$iname)];
                }
            }
            $isaCount = $this->memberRowsSorted($isaPairs, true, $isaSubRows, $isaAncRows);
        }
        // The (name → is-a ids) table of a runtime-named instanceof, same
        // interning deadline. Every class, interface and enum is a possible
        // target; its row is the class ids that are-a it, flattened with
        // offsets, plus its own id for the strict (is_subclass_of) form.
        $isdNames = '';
        $isdOff = '';
        $isdOwn = '';
        $isdIds = '';
        $isdN = 0;
        $isdM = 0;
        if ($this->rt->needsIsaDyn) {
            /** @var array<string, int> $targets name → own id (-1: an interface) */
            $targets = [];
            foreach ($this->classes as $name => $cd) { $targets[$name] = $cd->classId; }
            foreach ($this->interfaceNames as $name => $unused) {
                if (!isset($targets[$name])) { $targets[$name] = -1; }
            }
            foreach ($this->enums as $name => $ed) {
                if (!isset($targets[$name])) { $targets[$name] = $ed->classId; }
            }
            // The engine's enum interfaces have no declaration to enumerate; every enum case is-a them.
            foreach (['UnitEnum', 'BackedEnum'] as $enumIface) {
                if (!isset($targets[$enumIface])) { $targets[$enumIface] = -1; }
            }
            // Sorted by lower-cased name for the binary search in {@see isaDynTable}.
            /** @var string[] $targetNames */
            $targetNames = [];
            foreach ($targets as $name => $unused) { $targetNames[] = (string)$name; }
            \usort($targetNames, fn (string $x, string $y): int => \strcmp(\strtolower($x), \strtolower($y)));
            foreach ($targetNames as $name) {
                $own = $targets[$name];
                $ids = $this->instanceofMatchIds((string)$name);
                if ($ids === []) { continue; }
                if ($isdN > 0) { $isdNames .= ', '; $isdOwn .= ', '; }
                $isdNames .= 'ptr ' . $this->litStr((string)$name);
                $isdOwn .= 'i64 ' . (string)$own;
                $isdOff .= ($isdN > 0 ? ', ' : '') . 'i64 ' . (string)$isdM;
                foreach ($ids as $id) {
                    $isdIds .= ($isdM > 0 ? ', ' : '') . 'i64 ' . (string)$id;
                    $isdM = $isdM + 1;
                }
                $isdN = $isdN + 1;
            }
            $isdOff .= ($isdN > 0 ? ', ' : '') . 'i64 ' . (string)$isdM;
        }
        $pxClsRows = '';
        $pxPrpRows = '';
        $pxCount = 0;
        if ($this->rt->needsPropExists) {
            /** @var string[][] $pxPairs */
            $pxPairs = [];
            foreach ($this->classes as $cd) {
                $disp = $this->displayClassName($cd->name);
                foreach ($this->reflAllProps($cd->name) as $p) { $pxPairs[] = [$disp, (string)$p]; }
            }
            $pxCount = $this->memberRowsSorted($pxPairs, false, $pxClsRows, $pxPrpRows);
        }
        // Emit each interned string constant as a headered @.str.N. A staged
        // module writes them afterwards in bounded chunks, avoiding a second
        // multi-hundred-MiB preamble string at peak codegen memory.
        if (!$this->deferStringGlobals) {
            foreach ($this->pool->all() as $id => $value) {
                $out .= $this->strGlobalDef($this->pool->sym((int)$id), $value, $this->pool->isEmpty($id));
        }
        }
        $out .= $globalCells;
        // Zero word: a null vec/assoc base (the empty-literal optimization
        // stores `[]` as a null ptr) is redirected here so a foreach length
        // load reads 0 instead of faulting. It is an EMPTY ARRAY, not a word: a
        // redirected base has its flags, capacity and buckets read too, and an
        // 8-byte object read at +32 is out of bounds — undefined behavior the
        // optimizer is free to turn into a trap. Read-only by contract (only
        // loads go through it), so a constant: the loads fold, and a module
        // split may copy it instead of sharing state.
        $out .= '@__mir_zero_word = private unnamed_addr constant ['
            . (string)\intdiv(\Compile\MemoryAbi::ARRAY_HEADER_SIZE, 8) . " x i64] zeroinitializer\n";
        // …or whenever the ARRAY rc trace is on: it names its caller through
        // {@see $out `@__mir_bt_top`} below, and a LIBRARY module needs no
        // backtraces of its own, so without this the stdlib emitted a call to
        // an undefined `@__mir_bt_top` and clang refused the module. Emitting
        // the ring under the same condition keeps ONE body for the name —
        // a second, backtrace-less variant would be an ODR split on a
        // linkonce_odr symbol, which is the hazard this file warns about.
        if ($this->rt->needsBacktrace || \Compile\Debug::$arrRcTrace
            || \Compile\Debug::$ccTrace) {
            // Runtime call-stack for backtraces: parallel name/line rings + depth.
            // linkonce_odr so user.o + stdlib.o share one stack.
            $out .= "@__mir_bt_name = linkonce_odr global [4096 x i64] zeroinitializer\n";
            $out .= "@__mir_bt_line = linkonce_odr global [4096 x i64] zeroinitializer\n";
            $out .= "@__mir_bt_depth = linkonce_odr global i64 0\n";
            // The file of each frame's call site (a string literal; 0 = none recorded).
            $out .= "@__mir_bt_file = linkonce_odr global [4096 x i64] zeroinitializer\n";
            if (\Compile\Debug::$btObjects) {
                // A frame's `$this`, valid while the name it was stamped beside is still the frame's name.
                $out .= "@__mir_bt_obj = linkonce_odr global [4096 x i64] zeroinitializer\n";
                $out .= "@__mir_bt_objn = linkonce_odr global [4096 x i64] zeroinitializer\n";
            }
            $out .= "define void @__mir_bt_push(ptr %name, i64 %line, ptr %file) alwaysinline {\n";
            $out .= "entry:\n";
            $out .= "  %d = load i64, ptr @__mir_bt_depth\n";
            $out .= "  %ok = icmp slt i64 %d, 4096\n";
            $out .= "  br i1 %ok, label %st, label %inc\n";
            $out .= "st:\n";
            $out .= "  %ni = ptrtoint ptr %name to i64\n";
            $out .= "  %np = getelementptr inbounds [4096 x i64], ptr @__mir_bt_name, i64 0, i64 %d\n";
            $out .= "  store i64 %ni, ptr %np\n";
            $out .= "  %lp = getelementptr inbounds [4096 x i64], ptr @__mir_bt_line, i64 0, i64 %d\n";
            $out .= "  store i64 %line, ptr %lp\n";
            $out .= "  %fi = ptrtoint ptr %file to i64\n";
            $out .= "  %fp = getelementptr inbounds [4096 x i64], ptr @__mir_bt_file, i64 0, i64 %d\n";
            $out .= "  store i64 %fi, ptr %fp\n";
            $out .= "  br label %inc\n";
            $out .= "inc:\n";
            $out .= "  %d1 = add i64 %d, 1\n";
            $out .= "  store i64 %d1, ptr @__mir_bt_depth\n";
            $out .= "  ret void\n}\n";
            // The call site's line as an offset from its function's base line,
            // which lives in `@.btl.<fn>` ({@see EmitLlvm::btPush}).
            $out .= "define void @__mir_bt_push_rel(ptr %name, ptr %base, i64 %delta, ptr %file) alwaysinline {\n";
            $out .= "entry:\n";
            $out .= "  %b = load i64, ptr %base\n";
            $out .= "  %line = add i64 %b, %delta\n";
            $out .= "  call void @__mir_bt_push(ptr %name, i64 %line, ptr %file)\n";
            $out .= "  ret void\n}\n";
            // A trampoline's frame: the line and file its caller left in the site slots
            // ({@see EmitLlvm::btSiteStore}), taken once — a trampoline reached from no
            // site (reflection, a callable string) is built-in code, with neither.
            $out .= "@__mir_bt_site_line = linkonce_odr global i64 0\n";
            $out .= "@__mir_bt_site_file = linkonce_odr global ptr null\n";
            $out .= "define void @__mir_bt_push_site(ptr %name) alwaysinline {\n";
            $out .= "entry:\n";
            $out .= "  %line = load i64, ptr @__mir_bt_site_line\n";
            $out .= "  %file = load ptr, ptr @__mir_bt_site_file\n";
            $out .= "  store i64 0, ptr @__mir_bt_site_line\n";
            $out .= "  store ptr null, ptr @__mir_bt_site_file\n";
            $out .= "  call void @__mir_bt_push(ptr %name, i64 %line, ptr %file)\n";
            $out .= "  ret void\n}\n";
            // The name of the frame on TOP of that stack, as a `%s` operand.
            //
            // `llvm.returnaddress` alone cannot name a caller here — the binary
            // is PIE and nothing in-process knows the slide — so every rc trace
            // that wanted to say WHO took a reference had to read this ring
            // instead. The obj/string trace already inlined that read
            // ({@see EmitLlvmRuntime::btNameIr}); the ARRAY runtime is built
            // through the typed IR builder and cannot paste text, so the read
            // lives here as a function both can call.
            //
            // Answers "?" rather than a null pointer when the stack is empty or
            // the slot was never filled: a `%s` of null is the allocator's
            // business, not the trace's.
            $out .= "@__mir_bt_unknown = private unnamed_addr constant [2 x i8] c\"?\\00\", align 1\n";
            $out .= "define ptr @__mir_bt_top() {\n";
            $out .= "entry:\n";
            $out .= "  %d = load i64, ptr @__mir_bt_depth\n";
            $out .= "  %ok = icmp sgt i64 %d, 0\n";
            $out .= "  %dc0 = icmp slt i64 %d, 4096\n";
            $out .= "  %dc = select i1 %dc0, i64 %d, i64 4096\n";
            $out .= "  %im = sub i64 %dc, " . (string)(1 + \Compile\Debug::$btTopSkip) . "\n";
            $out .= "  %ok2 = icmp sge i64 %im, 0\n";
            $out .= "  %okb = and i1 %ok, %ok2\n";
            $out .= "  %i = select i1 %okb, i64 %im, i64 0\n";
            $out .= "  %p = getelementptr inbounds [4096 x i64], ptr @__mir_bt_name, i64 0, i64 %i\n";
            $out .= "  %v = load i64, ptr %p\n";
            $out .= "  %set = icmp ne i64 %v, 0\n";
            $out .= "  %live = and i1 %okb, %set\n";
            $out .= "  %np = inttoptr i64 %v to ptr\n";
            $out .= "  %r = select i1 %live, ptr %np, ptr @__mir_bt_unknown\n";
            $out .= "  ret ptr %r\n}\n";
            $out .= "define void @__mir_bt_pop() alwaysinline {\n";
            $out .= "entry:\n";
            $out .= "  %d = load i64, ptr @__mir_bt_depth\n";
            $out .= "  %d1 = sub i64 %d, 1\n";
            $out .= "  store i64 %d1, ptr @__mir_bt_depth\n";
            $out .= "  ret void\n}\n";
        }
        if ($this->rt->needsCloArgc) {
            // The closure arity channel ({@see closureArityPrologue}). linkonce_odr:
            // a prelude body in stdlib.o calls a closure the program built.
            $out .= "@__mir_clo_fp = linkonce_odr global i64 0\n";
            $out .= "@__mir_clo_argc = linkonce_odr global i64 0\n";
        }
        if ($this->rt->needsFuncArgs) {
            // The func-args side channel. A call site targeting a callee that
            // asks stores its as-written argument count here; the callee's
            // prologue takes it, in its FIRST statement, before any nested call
            // can overwrite it. That ordering is the whole safety argument —
            // nothing executes between the store and the take, so generators
            // and fibers need no per-frame stack and one word is enough.
            //
            // Empty is -1, and the take RESETS it to -1. A frame entered from a
            // call site that did not push (a path the emitter does not
            // instrument) therefore reads -1 and falls back to its declared
            // parameter count — the answer this compiler gave before the
            // channel existed, rather than a stale count from an unrelated call.
            // linkonce_odr so user.o and stdlib.o share one slot.
            $out .= "@__mir_fa_argc = linkonce_odr global i64 -1\n";
            // Companion slot for arguments written past the callee's parameter
            // list, as a vec[cell] pointer (0 = none). Cleared by the same take
            // so it can never be read by a later, unrelated frame.
            $out .= "@__mir_fa_argx = linkonce_odr global i64 0\n";
            $out .= "define i64 @__mir_fa_take(i64 %declared) {\n";
            $out .= "entry:\n";
            $out .= "  %n = load i64, ptr @__mir_fa_argc\n";
            $out .= "  store i64 -1, ptr @__mir_fa_argc\n";
            $out .= "  %empty = icmp slt i64 %n, 0\n";
            $out .= "  %r = select i1 %empty, i64 %declared, i64 %n\n";
            $out .= "  ret i64 %r\n}\n";
            $out .= "define i64 @__mir_fa_takex() {\n";
            $out .= "entry:\n";
            $out .= "  %x = load i64, ptr @__mir_fa_argx\n";
            $out .= "  store i64 0, ptr @__mir_fa_argx\n";
            $out .= "  ret i64 %x\n}\n";
        }
        if ($this->rt->needsFnExists && $fnNamesCount > 0) {
            // The closed-world function-name table, for `function_exists($var)`, sorted
            // in strcmp order and BINARY-searched. It used to be a scan: ~1.9 thousand
            // strcmp calls on every miss, and a miss is the common answer — symfony's
            // ControllerResolver asks `function_exists('App\Controller\X')` for an
            // invokable controller on every request (3% of it).
            // The rows were interned above, before the pool was rendered.
            $n = $fnNamesCount;
            $out .= '@__mir_fn_names = internal constant [' . (string)$n . ' x ptr] ['
                  . $fnNamesRows . "]\n";
            $out .= "define i64 @__mir_fn_exists(ptr %name) {\n";
            $out .= "entry:\n";
            $out .= "  %isnull = icmp eq ptr %name, null\n";
            $out .= "  br i1 %isnull, label %miss, label %loop\n";
            $out .= "loop:\n";
            $out .= "  %lo = phi i64 [0, %entry], [%lo2, %next]\n";
            $out .= '  %hi = phi i64 [' . (string)$n . ", %entry], [%hi2, %next]\n";
            $out .= "  %done = icmp sge i64 %lo, %hi\n";
            $out .= "  br i1 %done, label %miss, label %body\n";
            $out .= "body:\n";
            $out .= "  %sum = add i64 %lo, %hi\n";
            $out .= "  %mid = lshr i64 %sum, 1\n";
            $out .= '  %p = getelementptr inbounds [' . (string)$n
                  . " x ptr], ptr @__mir_fn_names, i64 0, i64 %mid\n";
            $out .= "  %cand = load ptr, ptr %p\n";
            $out .= "  %c = call i32 @strcmp(ptr %name, ptr %cand)\n";
            $out .= "  %eq = icmp eq i32 %c, 0\n";
            $out .= "  br i1 %eq, label %hit, label %dir\n";
            $out .= "dir:\n";
            $out .= "  %lt = icmp slt i32 %c, 0\n";
            $out .= "  %mid1 = add i64 %mid, 1\n";
            $out .= "  %hi2 = select i1 %lt, i64 %mid, i64 %hi\n";
            $out .= "  %lo2 = select i1 %lt, i64 %lo, i64 %mid1\n";
            $out .= "  br label %next\n";
            $out .= "next:\n";
            $out .= "  br label %loop\n";
            $out .= "hit:\n";
            $out .= "  ret i64 1\n";
            $out .= "miss:\n";
            $out .= "  ret i64 0\n}\n";
            $this->rt->needsStrcmp = true;
        }
        if ($this->rt->needsMethodExists) {
            // php resolves a METHOD name case-insensitively.
            $out .= $this->memberExistsTable('mx', '__mir_method_exists',
                $mxClsRows, $mxMthRows, $mxCount, '__mir_name_icmp');
            // Closure exposes its private constructor to method_exists, but it is never callable.
            $closure = $this->strLitId($this->pool->intern('Closure'));
            $ctor = $this->strLitId($this->pool->intern('__construct'));
            $out .= "define i64 @__mir_callable_method_exists(ptr %cls, ptr %m) {\n";
            $out .= "entry:\n  %cn = icmp eq ptr %cls, null\n  %mn = icmp eq ptr %m, null\n";
            $out .= "  %missing = or i1 %cn, %mn\n  br i1 %missing, label %lookup, label %check\n";
            $out .= "check:\n  %c = call i32 @__mir_name_icmp(ptr %cls, ptr " . $closure . ")\n";
            $out .= "  %cm = call i32 @__mir_name_icmp(ptr %m, ptr " . $ctor . ")\n";
            $out .= "  %isclosure = icmp eq i32 %c, 0\n  %isctor = icmp eq i32 %cm, 0\n";
            $out .= "  %private = and i1 %isclosure, %isctor\n  br i1 %private, label %miss, label %lookup\n";
            $out .= "lookup:\n  %ret = call i64 @__mir_method_exists(ptr %cls, ptr %m)\n  ret i64 %ret\n";
            $out .= "miss:\n  ret i64 0\n}\n";
        }
        if ($this->rt->needsClassMethods) {
            $out .= $this->classMethodsTable($gcmCls, $gcmStart, $gcmCnt, $gcmMem, $gcmCount, $gcmTotal);
        }
        if ($this->rt->needsClassIsa) {
            // Both class names are runtime strings, so both compare
            // case-insensitively — php resolves a class name that way.
            $out .= $this->memberExistsTable('isa', '__mir_class_isa',
                $isaSubRows, $isaAncRows, $isaCount, '__mir_name_icmp');
        }
        if ($this->rt->needsIsaDyn) {
            $out .= $this->isaDynTable($isdNames, $isdOff, $isdOwn, $isdIds, $isdN, $isdM);
        }
        if ($this->rt->needsPropExists) {
            // …and a PROPERTY name case-SENSITIVELY. Same table, different
            // comparison — the one thing the two questions do not share.
            $out .= $this->memberExistsTable('px', '__mir_property_exists',
                $pxClsRows, $pxPrpRows, $pxCount, 'strcmp');
        }
        if ($this->rt->needsFibers) {
            $out .= $this->fiberRuntime();
        }
        if ($this->rt->needsExceptions) {
            // Exception runtime ({@see \Compile\Runtime\ExceptionRuntime}).
            // @__mir_thrown holds the exception a catch pad just took out of the
            // slot, until the catch binds it or a finally parks it.
            // linkonce_odr (NOT internal): the stdlib.o and the user .o share
            // one slot, and one `@__mc_uncaught_fn` — the fatal @main installs.
            $out .= "@__mir_thrown = linkonce_odr global ptr null\n";
            $out .= \Compile\Runtime\ExceptionRuntime::ir();
            // `$gen->throw($e)` pending injection: non-null = throw at the
            // next yield resume point (the suspended `yield` expression raises).
            if ($this->gen->throwUsed) {
                $out .= "@__mir_gen_throw = linkonce_odr global ptr null\n";
            }
            // Top-level fatal for an UNCAUGHT throw: @main stores it into
            // `@__mc_uncaught_fn`, which `@__mc_uncaught` calls when an exception
            // propagates out of @main ({@see \Compile\Mir\EhLowerIr}). Emitted
            // ONLY in the module that owns @main (the user program): its class
            // switch is module-specific, so a linkonce_odr copy in stdlib.o
            // (different class table) would be an ODR mismatch.
            if ($this->moduleHasMain) {
                $out .= "@.fmt.uncaught = private unnamed_addr constant [35 x i8] "
                      . "c\"PHP Fatal error:  Uncaught %s: %s\\0A\\00\", align 1\n";
                $out .= $this->emitUncaughtHandler();
            }
        }
        // The runtime's own libc demand, plus the per-builtin extras registered
        // in $libcExtra and the FFI externs. Keyed by symbol: declaring one
        // twice is a hard LLVM error, so everything routes through one map.
        // The compare cluster is mutually recursive: tagged_loose_eq / tagged_
        // compare route an ARRAY operand to __mir_array_loose_eq / __mir_array_
        // compare, which recurse back through tagged_* for the elements, and the
        // bool/null row of PHP's juggling table needs tagged_truthy. Emitting one
        // half alone leaves an undefined symbol, so any demand pulls the whole
        // cluster in — ahead of the libc decls below (which derive @strtod from
        // needsTaggedToFloat) and every runtime gate that its members depend on.
        if ($this->rt->needsTaggedEq || $this->rt->needsTaggedCompare) {
            $this->rt->needsTaggedEq      = true;
            $this->rt->needsTaggedCompare = true;
            $this->rt->needsTagged        = true;
            $this->rt->needsTaggedToFloat = true;
            $this->rt->needsTaggedTruthy  = true;
            // tagged_compare stringifies a number to compare it against a
            // NON-numeric string (PHP's `5 < "abc"`).
            $this->rt->needsTaggedToStr   = true;
            // …and releases the string it made ({@see taggedCompareRuntime}).
            $this->rt->needsRc            = true;
            $this->rt->needsStrRc         = true;
            $this->rt->needsStrcmp        = true;
            $this->rt->needsStrtod        = true;
        }
        // Profile mode's dump needs atexit/dprintf; route them through the
        // deduped map so they don't collide with the uncaught handler's own
        // dprintf declare (a raw redeclare is a hard LLVM error — it made
        // MANTICORE_PROFILE unusable on any module with exceptions).
        if (\Compile\Debug::$profile || \Compile\Debug::$allocTrace) {
            $this->libcExtra['atexit'] = 'declare i32 @atexit(ptr)';
            $this->libcExtra['dprintf'] = 'declare i32 @dprintf(i32, ptr, ...)';
        }
        // The collector's MANTICORE_CC_STATS census ({@see ccCensusIr}).
        if ($this->rt->needsCc) {
            $this->libcExtra['atexit'] = 'declare i32 @atexit(ptr)';
            $this->libcExtra['getenv'] = 'declare ptr @getenv(ptr)';
            $this->libcExtra['clock'] = 'declare i64 @clock()';
            $this->libcExtra['dprintf'] = 'declare i32 @dprintf(i32, ptr, ...)';
        }
        $decls = $this->rt->libcDecls(\Compile\Debug::$verify);
        foreach ($this->libcExtra as $sym => $line) { $decls[$sym] = $line; }
        foreach ($this->rtExterns as $sym => $line) { $decls[$sym] = $line; }
        foreach ($decls as $line) { $out .= $line . "\n"; }
        if ($this->rt->needsCliArgv) {
            // linkonce_odr: argc/argv are SET by @main in user.o and READ by
            // CLI helpers that may live in stdlib.o; per-.o internal copies
            // would leave stdlib reading 0/null. Coalesce to one address.
            $out .= "@__manticore_argc = linkonce_odr global i64 0\n";
            $out .= "@__manticore_argv = linkonce_odr global ptr null\n";
            $out .= "define i64 @manticore_cli_argc() {\nentry:\n";
            $out .= "  %a = load i64, ptr @__manticore_argc\n";
            $out .= "  ret i64 %a\n}\n";
            $out .= "define ptr @manticore_cli_argv(i64 %i) {\nentry:\n";
            $out .= "  %n = load i64, ptr @__manticore_argc\n";
            $out .= "  %lo = icmp slt i64 %i, 0\n";
            $out .= "  %hi = icmp sge i64 %i, %n\n";
            $out .= "  %oob = or i1 %lo, %hi\n";
            $out .= "  br i1 %oob, label %null, label %ok\n";
            $out .= "null:\n  ret ptr null\n";
            $out .= "ok:\n";
            $out .= "  %v = load ptr, ptr @__manticore_argv\n";
            $out .= "  %g = getelementptr inbounds ptr, ptr %v, i64 %i\n";
            $out .= "  %e = load ptr, ptr %g\n";
            $out .= "  ret ptr %e\n}\n";
        }
        if ($this->rt->needsEnviron) {
            // The process environment ($_SERVER / $_ENV). `environ` is the
            // POSIX `char **`: a NULL-terminated vector of "KEY=VALUE" strings,
            // provided by the C runtime of an EXECUTABLE on both Linux and
            // Darwin (a shared library on Darwin would need _NSGetEnviron —
            // we only ever emit executables). Count first, then index: that
            // mirrors the argc/argv pair above, so the PHP-side builder walks
            // a bounded range and never has to null-check a raw pointer.
            $out .= "@environ = external global ptr\n";
            $out .= "define i64 @manticore_env_count() {\nentry:\n";
            $out .= "  %e = load ptr, ptr @environ\n";
            $out .= "  br label %loop\n";
            $out .= "loop:\n";
            $out .= "  %i = phi i64 [ 0, %entry ], [ %i1, %next ]\n";
            $out .= "  %g = getelementptr inbounds ptr, ptr %e, i64 %i\n";
            $out .= "  %p = load ptr, ptr %g\n";
            $out .= "  %z = icmp eq ptr %p, null\n";
            $out .= "  br i1 %z, label %done, label %next\n";
            $out .= "next:\n";
            $out .= "  %i1 = add i64 %i, 1\n";
            $out .= "  br label %loop\n";
            $out .= "done:\n";
            $out .= "  ret i64 %i\n}\n";
            $out .= "define ptr @manticore_env_at(i64 %i) {\nentry:\n";
            $out .= "  %e = load ptr, ptr @environ\n";
            $out .= "  %g = getelementptr inbounds ptr, ptr %e, i64 %i\n";
            $out .= "  %p = load ptr, ptr %g\n";
            $out .= "  ret ptr %p\n}\n";
        }
        if ($this->rt->needsClock) {
            // time / microtime / hrtime, all off one clock_gettime. `struct
            // timespec` is { i64 tv_sec, i64 tv_nsec } on every 64-bit Linux and
            // Darwin, so a [2 x i64] alloca IS the struct — no per-OS layout.
            //
            // The argument is a LOGICAL clock (0 wall, else monotonic), because
            // CLOCK_MONOTONIC is 1 on Linux but 6 on Darwin. The OS is NOT
            // detected at compile time: `host_os()` rides the libc uname/calloc
            // bindings, whose bodies are EMPTY under the Zend seed — calling it
            // from an emitter is a hard crash the moment the seed compiles a
            // source that uses this builtin. So try Linux's id and fall back to
            // Darwin's: a wrong id is a clean EINVAL that leaves the buffer
            // untouched (verified on Darwin: id 1 → rc -1), never garbage.
            //
            // Seconds fold into the nanosecond count here, so the PHP side does
            // one division instead of reaching into the struct.
            $out .= "declare i32 @clock_gettime(i32, ptr)\n";
            $out .= "define i64 @manticore_clock_ns(i64 %logical) {\nentry:\n";
            $out .= "  %ts = alloca [2 x i64], align 8\n";
            $out .= "  %mono = icmp ne i64 %logical, 0\n";
            $out .= "  br i1 %mono, label %m1, label %wall\n";
            $out .= "wall:\n";
            $out .= "  %rcw = call i32 @clock_gettime(i32 0, ptr %ts)\n";
            $out .= "  br label %read\n";
            $out .= "m1:\n";
            $out .= "  %rc1 = call i32 @clock_gettime(i32 1, ptr %ts)\n";
            $out .= "  %bad = icmp ne i32 %rc1, 0\n";
            $out .= "  br i1 %bad, label %m6, label %read\n";
            $out .= "m6:\n";
            $out .= "  %rc6 = call i32 @clock_gettime(i32 6, ptr %ts)\n";
            $out .= "  br label %read\n";
            $out .= "read:\n";
            $out .= "  %sp = getelementptr inbounds [2 x i64], ptr %ts, i64 0, i64 0\n";
            $out .= "  %s = load i64, ptr %sp\n";
            $out .= "  %np = getelementptr inbounds [2 x i64], ptr %ts, i64 0, i64 1\n";
            $out .= "  %n = load i64, ptr %np\n";
            $out .= "  %sn = mul i64 %s, 1000000000\n";
            $out .= "  %t = add i64 %sn, %n\n";
            $out .= "  ret i64 %t\n}\n";
        }
        if ($this->rt->needsPool) {
            $out .= $this->offloadRuntime();
        }
        if ($this->rt->needsStdStreams) {
            // STDIN/STDOUT/STDERR resolve to libc's own FILE* globals so a
            // fwrite(STDOUT, ...) shares the SAME buffer as echo (printf →
            // stdout) and ordering matches PHP. The symbol names differ per
            // libc: glibc exports `stdin/stdout/stderr`; the Apple/BSD libc
            // exports `__stdinp/__stdoutp/__stderrp`. We pick by host_os() — a
            // runtime call (NOT the PHP_OS constant, which would fold via
            // host_os() at lower time and crash the Zend cold-seed). This block
            // only runs when the program uses a stream; the compiler's own src/
            // never does, so the seed never executes it under Zend.
            $darwin = \Manticore\is_darwin();
            $syms = $darwin
                ? ['stdin' => '__stdinp', 'stdout' => '__stdoutp', 'stderr' => '__stderrp']
                : ['stdin' => 'stdin', 'stdout' => 'stdout', 'stderr' => 'stderr'];
            foreach ($syms as $name => $sym) {
                $out .= '@' . $sym . " = external global ptr\n";
                $out .= 'define ptr @manticore_' . $name . "() {\nentry:\n";
                $out .= '  %p = load ptr, ptr @' . $sym . "\n";
                $out .= "  ret ptr %p\n}\n";
            }
        }
        // The cell echo / (string) helpers now format floats through
        // __mir_float_to_str (PHP scientific form), so pull it — and the rc
        // release the echo helper uses — in ahead of their own emission below.
        if ($this->rt->needsTaggedEcho || $this->rt->needsTaggedToStr) {
            $this->rt->needsFloatStr = true;
        }
        if ($this->rt->needsTaggedEcho) {
            $this->rt->needsStrRc = true;
        }
        $out .= $this->profileRuntime();
        $out .= $this->shutdownRuntime();
        $out .= $this->obShutdownRuntime();
        $out .= $this->dtorRegRuntime();
        $out .= $this->allocRuntime();
        if ($this->rt->needsOutBuf) {
            $out .= $this->outBufRuntime();
        }
        if ($this->rt->needsFloatStr) {
            $out .= $this->floatToStrImpl('@__mir_float_to_str', '@__mir_str_alloc');
            if ($this->rt->needsArena) {
                $out .= $this->floatToStrImpl('@__mir_float_to_str_arena', '@__mir_str_alloc_arena');
            }
        }
        if ($this->rt->needsFloatShortest) {
            $out .= $this->floatShortestImpl();
        }
        if ($this->rt->needsIntToStr()) {
            $out .= $this->intToStrRuntime();
        }
        if ($this->rt->needsIntToStr() || $this->rt->needsOutBuf) {
            $out .= $this->intFmtRuntime();
        }
        if ($this->rt->needsBoxInt()) {
            $out .= $this->boxIntRuntime();
        }
        if ($this->rt->needsTagged) {
            $out .= $this->taggedRuntime();
        }
        if ($this->rt->needsCellAssert) {
            $out .= $this->cellAssertRuntime();
        }
        if ($this->rt->needsTaggedEcho) {
            $out .= $this->taggedEchoRuntime();
        }
        if ($this->rt->needsTaggedToStr) {
            $out .= $this->taggedToStrRuntime();
        }
        if ($this->rt->needsCellToStrPtr) {
            $out .= $this->cellToStrPtrRuntime();
        }
        if ($this->rt->needsImplodeCell) {
            $out .= $this->implodeCellRuntime();
        }
        if ($this->rt->needsTaggedToInt) {
            $out .= $this->taggedToIntRuntime();
        }
        if ($this->rt->needsRecvBad) {
            $out .= $this->recvBadRuntime();
        }
        if ($this->rt->needsCellToIntArg) {
            $out .= $this->cellToIntArgRuntime();
            $out .= $this->cellIntBadRuntime();
        }
        if ($this->rt->needsStrtol) {
            $out .= $this->strToIntRuntime();
        }
        if ($this->rt->needsTaggedToFloat) {
            $out .= $this->taggedToFloatRuntime();
        }
        if ($this->rt->needsTaggedCompare) {
            $out .= $this->taggedCompareRuntime();
            $out .= $this->arrayCompareRuntime();
        }
        if ($this->rt->needsTaggedEq) {
            $out .= $this->taggedEqRuntime();
        }
        if ($this->rt->needsTaggedArith) {
            if (!isset($this->libcExtra['llvm.sadd.with.overflow.i64'])) { $out .= "declare {i64, i1} @llvm.sadd.with.overflow.i64(i64, i64)\n"; }
            if (!isset($this->libcExtra['llvm.ssub.with.overflow.i64'])) { $out .= "declare {i64, i1} @llvm.ssub.with.overflow.i64(i64, i64)\n"; }
            if (!isset($this->libcExtra['llvm.smul.with.overflow.i64'])) { $out .= "declare {i64, i1} @llvm.smul.with.overflow.i64(i64, i64)\n"; }
            $out .= $this->taggedArithRuntime();
        }
        if ($this->rt->needsTaggedTruthy) {
            $out .= $this->taggedTruthyRuntime();
        }
        if ($this->rt->needsConcat) {
            $out .= $this->concatRuntime();
        }
        $out .= $this->stringBuiltinRuntime();
        // Unified PhpArray runtime (docs/design/memory-abi.md §4) — the ONLY array
        // runtime; driven by a BareHost (libc malloc, no arena / rc-trace
        // / profile). Render functions only; the external declares above
        // own the libc symbols.
        $arrMod = new LlvmModule('mir_array_rt');
        (new UnifiedArrayRuntime($arrMod, new BareHost()))->emitAll();
        $out .= "\n" . $arrMod->emitFunctionsOnly();
        if ($this->rt->needsCellKey) {
            $out .= $this->cellKeyRuntime();
        }
        $out .= $this->emitEnumTables();
        $out .= "\n";
        if ($this->rt->needsNbufTbaa) {
            // The module's only metadata: header vs element of a native buffer
            // ({@see nbufTbaa}). Unnamed top-level lines ride in every split part.
            $out .= "!0 = !{!\"manticore tbaa\"}\n!1 = !{!\"nbuf.hdr\", !0, i64 0}\n!2 = !{!\"nbuf.elem\", !0, i64 0}\n"
                  . "!3 = !{!1, !1, i64 0}\n!4 = !{!2, !2, i64 0}\n";
        }
        return $out;
    }

    /**
     * Per-enum globals: a `<Enum>__names` array of case-name string
     * ptrs (indexed by ordinal), and — for a backed enum — a
     * `<Enum>__values` array (i64 for int backing, ptr for string).
     */
    private function emitEnumTables(): string
    {
        $out = '';
        foreach ($this->enums as $name => $ed) {
            // Fold `\` for the LLVM symbol infix (namespaced enums); string
            // CONTENT (case names / backing values) stays as-is.
            $mn = $this->mangle($name);
            $n = \count($ed->caseNames);
            // case-name strings + names table
            $namePtrs = [];
            $i = 0;
            foreach ($ed->caseNames as $cn) {
                $sym = '@' . $mn . '__nm_' . (string)$i;
                $out .= $this->strGlobalDef($sym, $cn);
                $namePtrs[] = 'ptr ' . $this->strSymBytes($sym);
                $i = $i + 1;
            }
            $out .= '@' . $mn . '__names = private unnamed_addr constant ['
                  . (string)$n . ' x ptr] [' . \implode(', ', $namePtrs) . "]\n";
            $backing = $this->edBacking($ed);
            if ($backing === 'int') {
                $vals = [];
                foreach ($ed->intValues as $v) { $vals[] = 'i64 ' . (string)$v; }
                $out .= '@' . $mn . '__values = private unnamed_addr constant ['
                      . (string)$n . ' x i64] [' . \implode(', ', $vals) . "]\n";
            } elseif ($backing === 'string') {
                $vptrs = [];
                $j = 0;
                foreach ($ed->strValues as $sv) {
                    $sym = '@' . $mn . '__vs_' . (string)$j;
                    $out .= $this->strGlobalDef($sym, $sv);
                    $vptrs[] = 'ptr ' . $this->strSymBytes($sym);
                    $j = $j + 1;
                }
                $out .= '@' . $mn . '__values = private unnamed_addr constant ['
                      . (string)$n . ' x ptr] [' . \implode(', ', $vptrs) . "]\n";
            }
            $out .= $this->emitEnumCellSingletons($name, $ed);
        }
        return $out;
    }

    /**
     * `__mir_int_len(v) -> i64` decimal char count (digits + '-'), and
     * `__mir_int_fmt(base, off, v)` writing that decimal at `base+off` (no NUL).
     * Lets a concat with an int operand format it straight into the fused
     * buffer — no `__mir_int_to_str` temp string, memcpy, or release. Same
     * unsigned-magnitude digit loop as {@see intToStrImpl} (INT_MIN-safe).
     */
    private function intFmtRuntime(): string
    {
        $out  = "\ndefine i64 @__mir_int_len(i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %isz = icmp eq i64 %v, 0\n";
        $out .= "  br i1 %isz, label %zero, label %nz\n";
        $out .= "zero:\n  ret i64 1\n";
        $out .= "nz:\n";
        $out .= "  %neg = icmp slt i64 %v, 0\n";
        $out .= "  %nvneg = sub i64 0, %v\n";
        $out .= "  %av = select i1 %neg, i64 %nvneg, i64 %v\n";
        $out .= "  br label %cnt\n";
        $out .= "cnt:\n";
        $out .= "  %ct = phi i64 [ %av, %nz ], [ %cq, %cnt ]\n";
        $out .= "  %cn = phi i64 [ 0, %nz ], [ %cn1, %cnt ]\n";
        $out .= "  %cq = udiv i64 %ct, 10\n";
        $out .= "  %cn1 = add i64 %cn, 1\n";
        $out .= "  %cmore = icmp ne i64 %cq, 0\n";
        $out .= "  br i1 %cmore, label %cnt, label %done\n";
        $out .= "done:\n";
        $out .= "  %signb = zext i1 %neg to i64\n";
        $out .= "  %total = add i64 %cn1, %signb\n";
        $out .= "  ret i64 %total\n";
        $out .= "}\n";

        $out .= "\ndefine void @__mir_int_fmt(ptr %base, i64 %off, i64 %v) {\n";
        $out .= "entry:\n";
        $out .= "  %buf = getelementptr inbounds i8, ptr %base, i64 %off\n";
        $out .= "  %isz = icmp eq i64 %v, 0\n";
        $out .= "  br i1 %isz, label %zero, label %nz\n";
        $out .= "zero:\n  store i8 48, ptr %buf\n  ret void\n";
        $out .= "nz:\n";
        $out .= "  %neg = icmp slt i64 %v, 0\n";
        $out .= "  %nvneg = sub i64 0, %v\n";
        $out .= "  %av = select i1 %neg, i64 %nvneg, i64 %v\n";
        $out .= "  br label %cnt\n";
        $out .= "cnt:\n";
        $out .= "  %ct = phi i64 [ %av, %nz ], [ %cq, %cnt ]\n";
        $out .= "  %cn = phi i64 [ 0, %nz ], [ %cn1, %cnt ]\n";
        $out .= "  %cq = udiv i64 %ct, 10\n";
        $out .= "  %cn1 = add i64 %cn, 1\n";
        $out .= "  %cmore = icmp ne i64 %cq, 0\n";
        $out .= "  br i1 %cmore, label %cnt, label %cntdone\n";
        $out .= "cntdone:\n";
        $out .= "  %signb = zext i1 %neg to i64\n";
        $out .= "  %total = add i64 %cn1, %signb\n";
        $out .= "  %mb = select i1 %neg, i8 45, i8 0\n";
        $out .= "  store i8 %mb, ptr %buf\n";
        $out .= "  %lastpos = sub i64 %total, 1\n";
        $out .= "  br label %wr\n";
        $out .= "wr:\n";
        $out .= "  %wt = phi i64 [ %av, %cntdone ], [ %wq, %wr ]\n";
        $out .= "  %wp = phi i64 [ %lastpos, %cntdone ], [ %wp1, %wr ]\n";
        $out .= "  %wq = udiv i64 %wt, 10\n";
        $out .= "  %wr10 = urem i64 %wt, 10\n";
        $out .= "  %wch = add i64 %wr10, 48\n";
        $out .= "  %wch8 = trunc i64 %wch to i8\n";
        $out .= "  %wdst = getelementptr inbounds i8, ptr %buf, i64 %wp\n";
        $out .= "  store i8 %wch8, ptr %wdst\n";
        $out .= "  %wp1 = sub i64 %wp, 1\n";
        $out .= "  %wmore = icmp ne i64 %wq, 0\n";
        $out .= "  br i1 %wmore, label %wr, label %wrdone\n";
        $out .= "wrdone:\n  ret void\n";
        $out .= "}\n";
        return $out;
    }

    /**
     * A by-value param whose docblock claims a concrete element and that a cell site floored to cell elements
     * ({@see \Compile\Mir\Param::$docClaim}): the claim is checked here, at entry, where php raises a param's
     * TypeError — `f(): Argument #1 ($xs) must be of type int, string given`. The buffer is only read
     * (`__mir_claim_check`); the param keeps its cell representation.
     */
    private function emitClaimChecks(FunctionDef $fn): string
    {
        $out = '';
        $first = $fn->params[0]->name ?? '';
        $base = $first === 'this' ? 0 : 1;
        $dollar = \strpos($fn->name, '$');
        $display = $dollar === false ? $fn->name : \substr($fn->name, 0, $dollar);
        if (\str_starts_with($display, '__closure_')) {
            $display = '{closure}';
        } elseif (isset($this->fnDisplayNames[$display])) {
            $display = \str_replace('->', '::', $this->fnDisplayNames[$display]);
        }
        foreach ($fn->params as $i => $p) {
            $claim = $p->docClaim;
            if ($claim === null || !$p->docElemClaim || $p->byRef || $p->variadic) { continue; }
            if (!$p->type->isArray() || ($p->type->element->kind ?? '') !== Type::KIND_CELL) { continue; }
            $el = $claim->element;
            $outer = $this->elementHintCodeForType($el);
            if ($outer === null || $outer === \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) { continue; }
            $inner = 0;
            $want = $el;
            if ($el !== null && $el->isArray() && !$el->isShape() && $el->element !== null) {
                $ic = $this->elementHintCodeForType($el->element);
                if ($ic !== null && $ic !== \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) { $inner = $ic; $want = $el->element; }
            }
            // the argument itself: a boxed param's slot already holds the box address
            $m = $this->ssa->allocReg();
            $out .= '  ' . $m . ' = and i64 %arg.' . $p->name . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
            $pp = $this->ssa->allocReg();
            $out .= '  ' . $pp . ' = inttoptr i64 ' . $m . " to ptr\n";
            $bad = $this->ssa->allocReg();
            $out .= '  ' . $bad . ' = call i64 @__mir_claim_check(ptr ' . $pp . ', i64 ' . (string)$outer . ', i64 ' . (string)$inner . ")\n";
            $head = $display . '(): Argument #' . (string)($i + $base) . ' ($' . $p->name . ') must be of type '
                . $this->claimKindName($want) . ', ';
            $arms = [];
            foreach ([[1, 'int'], [2, 'bool'], [3, 'null'], [4, 'string'], [6, 'float'], [7, 'array'], [8, 'object']] as $g) {
                $c = $this->ssa->allocReg();
                $out .= '  ' . $c . ' = icmp eq i64 ' . $bad . ', ' . (string)$g[0] . "\n";
                $arms[] = [$c, $head . $g[1] . ' given'];
            }
            $out .= $this->emitColdRaise($arms, 'TypeError');
        }
        return $out;
    }

    /** php's name of a claimed element kind ({@see emitClaimChecks}). */
    private function claimKindName(?Type $t): string
    {
        $k = $t === null ? '' : $t->kind;
        if ($k === Type::KIND_INT) { return 'int'; }
        if ($k === Type::KIND_FLOAT) { return 'float'; }
        if ($k === Type::KIND_STRING) { return 'string'; }
        if ($k === Type::KIND_BOOL) { return 'bool'; }
        if ($k === Type::KIND_ARRAY) { return 'array'; }
        if ($k === Type::KIND_OBJ && $t->class !== null && $t->class !== '') { return \ltrim($t->class, '\\'); }
        return 'mixed';
    }

    /** An emit failure names the function it came from. */
    private function emitFunction(FunctionDef $fn): string
    {
        if ($this->dumpMirOnly === null) {
            $dm = \getenv('MANTICORE_DUMP_MIR');
            $this->dumpMirOnly = \is_string($dm) ? $dm : '';
        }
        if ($this->dumpMirOnly !== '' && \str_contains($fn->name, $this->dumpMirOnly)) {
            \error_log(\Compile\Mir\Dump::fn($fn));
        }
        try {
            return $this->emitFunctionBody($fn);
        } catch (\Throwable $e) {
            $want = \getenv('MANTICORE_DUMP_FN');
            if (\is_string($want) && $want !== '' && \str_contains($fn->name, $want)) { \error_log(\Compile\Mir\Dump::fn($fn)); }
            throw new \RuntimeException($e->getMessage() . ' (in ' . $fn->name . ')');
        }
    }

    private function emitFunctionBody(FunctionDef $fn): string
    {
        // Signature-only stdlib import: emit a bare `declare`, no body. The
        // definition is linked from the prebuilt stdlib.o. Uniform i64 ABI →
        // arity-many i64 params (variadic packs into one vec arg → one param).
        if ($fn->isExtern) {
            $params = '';
            $first = true;
            foreach ($fn->params as $ignored) {
                if (!$first) { $params .= ', '; }
                $first = false;
                $params .= 'i64';
            }
            return 'declare i64 @manticore_' . $this->mangle($fn->name)
                . '(' . $params . ")\n";
        }
        $this->ssa->reset();
        $this->ehOn = false;
        $this->ehPersonality = false;
        $this->resetCellGuardFrame();
        $this->frame->name = $fn->name;
        $this->frame->file = $fn->file;
        $this->own->fnName = $fn->name;
        $this->frame->isPrelude = $fn->isPrelude;
        $this->frame->body = $fn->body;
        $this->frame->hasArena = false;
        $this->arena->vecAllocated = false;
        $this->arena->vecLocals = [];
        $this->arena->tryMarkCur = [];
        $this->arena->tryMarkUsed = [];
        $this->arena->tryMarkArmed = [];
        $this->arena->tryMarkOpen = [];
        $this->locals->slots = [];
        $this->locals->globalBacked = [];
        $this->locals->globalBackedType = [];
        $this->locals->hasTry = false;
        $this->frame->mutatedVecLocals = [];
        $this->arrayHintedParams = [];
        // Call-site scratch read into the virtual-dispatch KEY: left over from the
        // previous body, it made this body depend on what was emitted before it.
        $this->vdSiteArgc = 0;
        $this->arrayHintedRefParams = [];
        foreach ($fn->params as $ahp) {
            if ($ahp->arrayHinted && !$ahp->byRef) { $this->arrayHintedParams[$ahp->name] = true; }
            if ($ahp->arrayHinted && $ahp->byRef) { $this->arrayHintedRefParams[$ahp->name] = true; }
        }
        $this->writtenNames = [];
        $this->writtenNamesFn = $fn->name;
        $this->wnFnBody = $fn->body;
        $this->wnFnParams = [];
        $this->byRefParamNames = [];
        foreach ($fn->params as $wp) {
            $this->wnFnParams[$wp->name] = true;
            if ($wp->byRef) { $this->byRefParamNames[$wp->name] = true; }
        }
        $this->arrayKeyLocalsFn = '';
        if ($this->arrayHintedParams !== []) { $this->collectWrittenNames($fn->body); }
        $this->collectMutatedVecs($fn->body);
        $this->locals->collectStatics($fn->body);
        $this->locals->collectHasTry($fn->body);
        // Top-level (`__main`) vars named in any `global $x` share the
        // same `@g_x` cell so writes are visible inside functions.
        if ($fn->name === '__main') {
            foreach ($this->globalVarNames as $gname) {
                $this->locals->globalBacked[$gname] = '@g_' . $gname;
            }
        }
        $this->locals->aliasBoxNames = LocalSlots::aliasBoxNames($fn, $this->globalVarNames);
        $this->locals->numLocals = \Compile\Mir\NumLocals::of($fn);
        $this->locals->numSlots = [];
        $this->cf->reset();
        // By-ref params: the slot holds the caller's variable address;
        // loads/stores deref it.
        $this->locals->refLocals = [];
        $this->locals->ownedBoxes = [];
        $this->locals->byRefParamWb = [];
        $this->locals->refParamTypes = [];
        $this->locals->refParamRetyped = [];
        $this->locals->captureRefs = [];
        $this->locals->aliasLocals = [];
        foreach ($fn->params as $p) {
            if ($p->byRef) {
                $this->locals->refLocals[$p->name] = true;
                $this->locals->refParamTypes[$p->name] = $p->type;
                if ($p->retypedByRef) { $this->locals->refParamRetyped[$p->name] = true; }
            }
        }
        $this->frame->returnsByRef = $fn->returnsByRef;
        $this->frame->returnType = $fn->returnType;
        $this->frame->isClosure = false;
        $this->frame->holdsEnv = false;
        $this->frame->captureNames = [];
        $this->frame->isMain = false;
        $this->frame->isTrampoline = \Compile\Mir\Passes\TrampolineSynth::isSynthReturn($fn->name);

        $isMain = $fn->name === '__main';
        // one context serves the module: the previous generator's rebound words are not this function's
        $this->gen->unbound = [];
        if ($isMain) {
            // Library build (stdlib.o): no entry point — the program supplies
            // its own `@main`. The bundled stdlib has no top-level code, so
            // dropping `__main` loses nothing.
            if ($this->emitLibrary) { $this->frame->body = null; return ''; }
            $mainBody = $this->emitMain($fn);
            $this->frame->body = null;
            return $mainBody;
        }
        if ($fn->ffiSymbol !== null) {
            $ffiBody = $this->emitFfiWrapper($fn);
            $this->frame->body = null;
            return $ffiBody;
        }
        if ($fn->isGenerator) {
            $generatorBody = $this->emitGenerator($fn);
            $this->frame->body = null;
            return $generatorBody;
        }
        // A by-ref return hands out an address inside the env: its call site holds it ({@see EmitLlvmCalls::invokeHoldsCallee}).
        $this->frame->holdsEnv = ($this->closureCaptures[$fn->name] ?? -1) > 0 && !$fn->returnsByRef
            && \Compile\Mir\ClosureEnvHold::needed($fn);
        $this->ehBegin($fn);

        // A closure fn takes an env ptr (the closure struct) followed by
        // its declared params; its first `capCnt` "params" are captures
        // unpacked from env slot 1+ rather than passed by the caller.
        $capCnt = $this->closureCaptures[$fn->name] ?? -1;
        $isClosure = $capCnt >= 0;
        $this->frame->isClosure = $isClosure;
        $this->frame->erasedArrayReturn = \Compile\Mir\Ownership::erasedArrayReturn($fn);
        $this->frame->erasedCond = null;
        for ($ci = 0; $ci < $capCnt; $ci = $ci + 1) {
            $this->frame->captureNames[$fn->params[$ci]->name] = true;
        }
        // The built-in Throwable/Exception/Error hierarchy is identical
        // boilerplate in every module, so emit it `linkonce_odr` — that lets
        // a user object link against the prebuilt stdlib.o (which also carries
        // the prelude) without duplicate-symbol errors, and lets the linker
        // drop it when a program references no exceptions. No-op for a lone .o.
        //
        // DO NOT change this to `internal` without also making every module emit
        // its own copy: a program linked against stdlib.o does not always emit
        // the prelude functions it calls, and relies on coalescing to stdlib.o's
        // copy. Marking them internal makes the symbol vanish, the stub
        // generator fills it with `return 0`, and e.g. sort() silently becomes a
        // no-op — measured, not theoretical.
        //
        // linkonce_odr keeps ONE copy, so every copy must be identical. That is
        // an obligation on the passes, not on this linkage: see
        // InferScans::scanCallSiteRefParams, which no longer narrows a prelude
        // param from module-local call sites precisely because doing so gave
        // sort() an arena body in one object and a refcount body in another,
        // under this one symbol. Any future pass that specialises a body must
        // either skip prelude functions or encode the specialisation in the
        // mangled name, the way Monomorphize does with its $mono$ suffixes.
        $linkage = $fn->isPrelude ? 'linkonce_odr ' : '';
        // Fused-builtin helpers (`__mc_fuse_inarray_0`, …) are per-module synthetics
        // monomorphized to THIS module's call-site types — the SAME name carries a
        // DIFFERENT body in another module, so linkonce_odr (pick-one) would
        // miscompile and external linkage duplicate-symbols at link. `internal`
        // (like closures) keeps each module's copy private; the counter makes the
        // name unique within the module, and Sig never exports it.
        if (\str_starts_with($fn->name, '__mc_fuse_') || $fn->moduleLocal) { $linkage = 'internal '; }
        if ($isClosure) {
            $paramSig = 'ptr %env';
            $optIdx = $this->closureOptionalParams($fn, $capCnt);
            for ($pi = $capCnt; $pi < \count($fn->params); $pi = $pi + 1) {
                $paramSig .= ', i64 %arg.' . $fn->params[$pi]->name . (isset($optIdx[$pi]) ? '.in' : '');
            }
            // Closures are dispatched through a function pointer stored in
            // their env struct, never referenced by external symbol across a
            // compilation unit — so `internal` linkage. Their names are
            // per-module counters (`__closure_N`); without internal linkage a
            // user object and the prebuilt stdlib.o (whose ctype arrow-fns are
            // also `__closure_N`) collide at link time.
            $header = 'define internal i64 @manticore_' . $this->mangle($fn->name) . '(' . $paramSig . ')'
                . $this->closureMetaPrefix($fn->name, $capCnt) . " {\nentry:\n";
            $sinkPath = '';
            if ($this->streamIrPath !== '') {
                $sinkPath = $this->streamIrPath . '.fnraw.' . (string)$this->functionTextCounter;
                $this->functionTextCounter = $this->functionTextCounter + 1;
            }
            $bodySink = new FunctionTextSink($sinkPath);
            $bodySink->write($header);
            if ($optIdx !== []) {
                $bodySink->write($this->closureArityPrologue($fn, $capCnt, $optIdx));
            }
            if ($this->frame->holdsEnv) { $bodySink->write($this->envHoldIr()); }
            for ($pi = 0; $pi < $capCnt; $pi = $pi + 1) {
                $cn = $fn->params[$pi]->name;
                if ($fn->params[$pi]->byRef) { $this->locals->captureRefs[$cn] = true; }
                $slot = $this->ssa->allocReg();
                $this->locals->slots[$cn] = $slot;
                $bodySink->write($this->localSlotAlloca($slot));
                $gep = $this->ssa->allocReg();
                $bodySink->write('  ' . $gep . ' = getelementptr inbounds i64, ptr %env, i64 ' . (string)($pi + 1) . "\n");
                $cv = $this->ssa->allocReg();
                $bodySink->write('  ' . $cv . ' = load i64, ptr ' . $gep . "\n");
                $bodySink->write('  store i64 ' . $cv . ', ptr ' . $slot . "\n");
                if (\Compile\Mir\VecCopyOnAssign::paramCopiedOnEntry($fn, $fn->params[$pi], true)) {
                    $bodySink->write($this->arrayHintedEntryMask($fn->params[$pi], $slot));
                    $bodySink->write($this->paramEntryCopyIr($fn->params[$pi], $slot));
                }
            }
            for ($pi = $capCnt; $pi < \count($fn->params); $pi = $pi + 1) {
                $pp = $fn->params[$pi];
                $cn = $pp->name;
                $slot = $this->ssa->allocReg();
                $this->locals->slots[$cn] = $slot;
                $bodySink->write($this->localSlotAlloca($slot));
                // Uniform closure ABI: the caller passes every scalar arg as a
                // tagged cell. A param declared a concrete scalar unboxes the
                // cell back to its repr here (cell / array / obj params stay raw;
                // a real heap ptr masks to identity, a by-ref slot is an address).
                if (!$pp->byRef && $this->isCellScalarParam($pp->type)) {
                    $this->lastValue = '%arg.' . $cn;
                    $this->lastValueType = 'i64';
                    $bodySink->write($this->unboxCellToType($pp->type));
                    $bodySink->write($this->coerceToI64());
                    $bodySink->write('  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n");
                } else {
                    $bodySink->write('  store i64 %arg.' . $cn . ', ptr ' . $slot . "\n");
                    // The same payload mask a named function's prologue takes:
                    // `$f(mk())` with `mk(): mixed` hands a bare-`array` param a
                    // tagged word, and the body's COW dereferenced the tag bits.
                    $bodySink->write($this->arrayHintedEntryMask($pp, $slot));
                    $bodySink->write($this->closurePtrParamMask($pp, $slot));
                    if (\Compile\Mir\VecCopyOnAssign::paramCopiedOnEntry($fn, $pp, true)) {
                        $bodySink->write($this->paramEntryCopyIr($pp, $slot));
                    }
                }
            }
        } else {
            $paramSig = '';
            $first = true;
            foreach ($fn->params as $p) {
                if (!$first) { $paramSig .= ', '; }
                $first = false;
                $paramSig .= 'i64 %arg.' . $p->name;
            }
            $header = 'define ' . $linkage . 'i64 @manticore_' . $this->mangle($fn->name) . '(' . $paramSig . ')' . " {\nentry:\n";
            $sinkPath = '';
            if ($this->streamIrPath !== '') {
                $sinkPath = $this->streamIrPath . '.fnraw.' . (string)$this->functionTextCounter;
                $this->functionTextCounter = $this->functionTextCounter + 1;
            }
            $bodySink = new FunctionTextSink($sinkPath);
            $bodySink->write($header);
            foreach ($fn->params as $p) {
                $slot = $this->ssa->allocReg();
                $this->locals->slots[$p->name] = $slot;
                $bodySink->write($this->localSlotAlloca($slot));
                $bodySink->write('  store i64 %arg.' . $p->name . ', ptr ' . $slot . "\n");
                // A by-value array-hinted slot is read as a RAW buffer pointer
                // throughout the body, so strip a NaN tag on entry. The call
                // sites try to do this (`unboxCellArg` + the array-hint mask),
                // but they can only act on what the ARGUMENT's static type says,
                // and an erased container hands back a boxed cell whose node is
                // typed as a plain array: symfony's
                // `array_filter($namespace['commands'], …)` reached
                // `__mir_array_live_len` with a tagged word and the release then
                // read `ptr-8` of it. Masking here is unconditional and free —
                // every userspace address fits the 48 payload bits, so it is the
                // identity on a value that was already raw. By-ref keeps aliasing
                // the caller's slot and must not be rewritten.
                // ⚠ NOT when the param was PROMOTED to a cell. An `array` param
                // stored into a `mixed` field is deliberately retyped cell so the
                // call site BOXES the argument (see
                // tests/aot/cases/array_param_mixed_field.php) — there the tag is
                // the point, and stripping it hands `var_dump` a raw buffer.
                $bodySink->write($this->arrayHintedEntryMask($p, $slot));
                // PHP arrays are values: a by-VALUE array param the body mutates
                // in place (`$x[] = …` / `$x[$k] = …` / nested `$x[0][] = …`) must
                // not alias the caller's buffer. Copy it on entry so the mutation
                // is private. A KNOWN nested `vec[vec[…]]` deep-clones each level
                // (`arrayCopyDepth`); anything else — incl. a bare `array` hint
                // that erased to unknown, or a cell/obj/string element — takes a
                // FLAT copy (depth 0), sound for a scalar/string/obj/cell element
                // (a nested array under an unknown type would still leak, but that
                // needs the concrete type). Gated on the DECLARED array hint so a
                // string param's `$s[0]=…` char-write is never mis-copied. By-ref
                // keeps aliasing the caller. The copy is the frame's own +1,
                // released at scope exit ({@see VecCopyOnAssign::paramCopiedOnEntry}).
                if (\Compile\Mir\VecCopyOnAssign::paramCopiedOnEntry($fn, $p, false)) {
                    $bodySink->write($this->paramEntryCopyIr($p, $slot));
                }
            }
        }
        $paramNames = [];
        $paramTypes = [];
        foreach ($fn->params as $p) { $paramNames[$p->name] = true; $paramTypes[$p->name] = $p->type; }
        $bodySink->write($this->preallocateLocals($fn->body));
        $bodySink->write($this->initOwnSlots($fn->body, $paramNames));
        // ⚠ Whatever this prologue gains, {@see emitMain} needs too. Top-level
        // code is a function like any other to the language and unlike any other
        // to this file, and a prologue step added to only one of the two is
        // invisible until a program happens to use the feature at top level —
        // which is exactly how the ref-cell box came to be missing from `__main`
        // while every function had it.
        // Heap-box locals captured BY-REFERENCE by a closure: an escaping
        // closure keeps the box alive after this frame returns, so the box
        // can't be a stack slot. The box is a 1-word heap cell; the local
        // becomes a refLocal (its slot holds the box ptr → load/store deref),
        // and `use (&$x)` captures `load slot` (the box ptr) via the refLocal
        // branch in emitClosure. Params are excluded (a by-ref capture param
        // already holds an inherited box ptr). The box leaks (bounded — one
        // per by-ref-captured local per call), like the generator frame.
        $this->locals->unsetNames = [];
        $this->locals->unsetTargets = [];
        $this->locals->unsetBound = [];
        $this->locals->collectUnsetNames($fn->body);
        $this->locals->byRefCaptured = [];
        $this->locals->collectByRefCaptured($fn->body);
        $this->noteBoundRefLocals($fn->body);
        $refCellNames = [];
        if ($this->locals->byRefCaptured !== [] && !$this->frame->returnsByRef) {
            $this->locals->collectRefCellSet($fn->body);
            $refCellNames = $this->locals->refCellTargets;
        }
        foreach ($this->locals->byRefCaptured as $bname => $_) {
            if (!isset($this->locals->slots[$bname])) { continue; }
            if (isset($this->locals->refLocals[$bname])) {
                if (isset($paramNames[$bname]) && !$this->frame->returnsByRef && !isset($refCellNames[$bname])
                    && !isset($this->locals->captureRefs[$bname]) && !isset($this->locals->aliasLocals[$bname])) {
                    $bodySink->write($this->boxCapturedByRefParamIr($bname));
                }
                continue;
            }
            if (isset($paramNames[$bname])) {
                if (isset($refCellNames[$bname])) { continue; }   // boxed as a cell by emitRefCellBoxes
                $bodySink->write($this->boxByRefCapturedParamIr($fn, $bname));
                continue;
            }
            $bodySink->write($this->newOwnedBoxIr($bname, $this->emptyBoxWord($bname)));
        }
        // a `static` / `global` name a by-ref foreach or a conditional `=&` rebinds: its slot points at the cell until then
        /** @var array<string, Type> $bound */
        $bound = [];
        if ($fn->name !== '__main') { LocalSlots::boundRefTypes($fn->body, $bound); }
        foreach ($bound as $bname => $_) {
            if (!isset($this->locals->globalBacked[$bname]) || isset($this->locals->slots[$bname])) { continue; }
            $slot = $this->ssa->allocReg();
            $ga = $this->ssa->allocReg();
            $bodySink->write('  ' . $slot . " = alloca i64\n  " . $ga . ' = ptrtoint ptr '
                . $this->locals->globalBacked[$bname] . " to i64\n  store i64 " . $ga . ', ptr ' . $slot . "\n");
            $this->locals->slots[$bname] = $slot;
        }
        // One i1 per global-backed name this function unsets: `unset($static)`
        // breaks the BINDING for the rest of this call and leaves the storage
        // alone ({@see EmitLlvmObjects::emitUnset}). The flag is what `isset()`
        // reads afterwards, since the cell still holds the value.
        foreach ($this->locals->unsetTargets as $uname => $_) {
            if (!isset($this->locals->globalBacked[$uname])) { continue; }
            $fl = $this->ssa->allocReg();
            $bodySink->write('  ' . $fl . " = alloca i64\n");
            $bodySink->write('  store i64 1, ptr ' . $fl . "\n");
            $this->locals->unsetBound[$uname] = $fl;
        }
        $bodySink->write($this->emitRefCellBoxes($fn->body, $paramNames, $fn));
        $bodySink->write($this->emitElemRefBoxSlots($fn->body));
        $this->ehFrameBoxesReady();
        // Stamp the correct backtrace frame name for a method now that the
        // callee identity is exact ($fn->name is stable — it drives the define
        // header). The caller pushed a bare method-name placeholder because a
        // stable receiver class isn't available at the call site under the
        // self-host. Overwrites this frame's name slot (index depth-1).
        if ($this->rt->needsBacktrace && isset($this->methodDisplay[$fn->name])) {
            $thisW = \Compile\Debug::$btObjects && ($fn->params[0]->name ?? '') === 'this' ? '%arg.this' : '';
            $bodySink->write($this->btNameFix($this->methodDisplay[$fn->name], $thisW));
        }
        $bodySink->write($this->ehLower($this->emitClaimChecks($fn)));
        // Keep top-level statement fragments separate while the function is
        // emitted. This is the same ordering contract as visitBlock(), but avoids
        // making one intermediate block string before emitFunction() joins the
        // prologue, body and implicit return. Nested blocks retain their visitor
        // contract; non-Block bodies use the original fallback.
        if ($fn->body->kind === Node::KIND_BLOCK) {
            // All module-wide scans and all per-function collection passes have
            // completed before emission. Once a top-level statement has produced
            // its three ordered fragments, no later emitter reads that subtree;
            // detach it immediately instead of retaining the entire MIR graph
            // until the function's LLVM string is materialised. This is a
            // compiler-only lifetime boundary: it does not touch target values,
            // PHP COW, or the order/content of emitted instructions.
            $stmtCount = \count($fn->body->stmts);
            for ($stmtIndex = 0; $stmtIndex < $stmtCount; $stmtIndex = $stmtIndex + 1) {
                $stmt = $fn->body->stmts[$stmtIndex];
                $bodySink->write($this->ehLower($this->emitNoDiscardWarn($stmt)));
                $bodySink->write($this->ehLower($this->ehMarkFrame($this->emitNode($stmt))));
                $bodySink->write($this->ehLower($this->emitDiscardedCallRelease($stmt)));
                unset($fn->body->stmts[$stmtIndex], $stmt);
            }
            unset($stmtCount, $stmtIndex);
        } else {
            $bodySink->write($this->ehLower($this->ehMarkFrame($this->emitNode($fn->body))));
        }
        // Uniform closure ABI: a closure's IMPLICIT return (fall off the end, or a
        // bare `return;`) must be a BOXED null, not raw 0 — a dynamic `callable`
        // caller reads the result by tag, so raw 0 decoded as float and
        // `$h(…) === null` was false for a void callback. {@see emitReturn}
        $bodySink->write($this->ehLower($this->emitOwnedBoxReleases([])));
        $bodySink->write('  ret i64 ' . $this->implicitReturnValue() . "\n" . $this->ehEnd() . '}');
        $body = $bodySink->finish() . "\n\n";
        // Do not keep the per-invocation chunk array alive through the return
        // boundary. Doctrine emits tens of thousands of functions; explicit
        // detachment is compiler-only lifetime management and does not affect
        // target values, COW, or the emitted bytes.
        unset($bodySink);
        // The frame is only a per-function analysis view. The emitted text no
        // longer needs the recursive MIR graph, so release this second owner
        // before returning to the module loop; FunctionDef is detached there.
        $this->frame->body = null;
        return $body;
    }

    /**
     * Heap-box every local a `&` POINTS AT from a storing position
     * (`$refs = [&$a]`), and make it a refLocal.
     *
     * Same box and same contract as the `use (&$x)` capture above, for the same
     * reason: the reference can outlive this frame, so the storage cannot be the
     * stack slot. Because the contract is `refLocals` — "the slot holds an
     * ADDRESS" — the load/store deref, {@see EmitLlvmLocals::byRefAddrOf}'s
     * forwarding arm and the three write-through plants all already speak it. A
     * promoted local therefore needs no new read or write path at all.
     *
     * The value that was in the slot moves INTO the box: the promotion has to be
     * invisible to the program, so `$a = 1; $refs = [&$a];` still sees 1 through
     * the reference.
     *
     * Bounded leak, exactly like the capture box: one word per ref-taken local
     * per call. A reference cell reaches its box only through the cell or the
     * slot, never as a bare pointer, so nothing reads a header it does not have.
     *
     * @param array<string, bool> $paramNames
     */
    /**
     * The closed-world (class, member) table plus the scan over it — what
     * answers `method_exists($o, $m)` / `property_exists($o, $p)` once either
     * name is a RUNTIME value. Two parallel `ptr` rows and a linear walk, the
     * same trade {@see $fnNamesRows} makes: the set is closed but large, so one
     * scan beats thousands of emitted blocks, and neither question is hot.
     *
     * An EMPTY table still defines the symbol — a module that asks the question
     * while declaring no classes has to link, and its answer is simply "no".
     *
     * `$cmp` is the member comparison: php matches a METHOD name
     * case-insensitively and a PROPERTY name exactly.
     */
    /** {@see RuntimeLibrary::nameIcmp}, once per module. */
    private function nameIcmpFn(): string
    {
        if ($this->nameIcmpEmitted) { return ''; }
        $this->nameIcmpEmitted = true;
        return \Compile\Mir\RuntimeLibrary::nameIcmp();
    }

    /**
     * `__mir_isa_dyn_m<token>(cid, name, strict)`: is an object of class id `cid` an
     * instance of the class / interface / enum NAMED `name`? One case-insensitive
     * binary search of the names, sorted lower-cased (php resolves a class name that
     * way; a leading `\` is skipped), then a scan of that name's is-a ids. A linear
     * scan here was 78% of a Laravel request: `Container::getCallbacksForType` runs
     * `$object instanceof $type` per callback type per resolved binding, over every
     * class in the program. `strict` refuses the
     * target's own id — is_subclass_of is proper.
     */
    private function isaDynTable(string $names, string $off, string $own, string $ids, int $n, int $m): string
    {
        $ln = $n > 0 ? $n : 1;
        $lm = $m > 0 ? $m : 1;
        $out = '@__mir_isd_names = internal constant [' . (string)$ln . ' x ptr] [' . ($n > 0 ? $names : 'ptr null') . "]\n";
        $out .= '@__mir_isd_own = internal constant [' . (string)$ln . ' x i64] [' . ($n > 0 ? $own : 'i64 -1') . "]\n";
        $out .= '@__mir_isd_off = internal constant [' . (string)($n + 1) . ' x i64] [' . $off . "]\n";
        $out .= '@__mir_isd_ids = internal constant [' . (string)$lm . ' x i64] [' . ($m > 0 ? $ids : 'i64 -1') . "]\n";
        // Named per MODULE: the preamble's bodies are linkonce_odr, and this one
        // reads this module's own tables.
        // The row of a runtime class name, -1 for none: php resolves it case-insensitively and
        // skips a leading `\`. ASCII folding, not libc's locale-aware strcasecmp.
        $find = '@' . $this->mirHelperSym('__mir_isd_find');
        $out .= "@__mir_isd_mk = internal global [256 x ptr] zeroinitializer\n";
        $out .= "@__mir_isd_mv = internal global [256 x i64] zeroinitializer\n";
        $out .= $this->nameIcmpFn();
        $out .= 'define i64 ' . $find . "(ptr %name0) {\n";
        $out .= "entry:\n";
        $out .= "  %isnull = icmp eq ptr %name0, null\n";
        $out .= "  br i1 %isnull, label %miss, label %strip\n";
        $out .= "strip:\n";
        $out .= "  %c0 = load i8, ptr %name0\n";
        $out .= "  %bs = icmp eq i8 %c0, 92\n";
        $out .= "  %name1 = getelementptr inbounds i8, ptr %name0, i64 1\n";
        $out .= "  %name = select i1 %bs, ptr %name1, ptr %name0\n";
        // A name is usually a long-lived string (an array key, a class constant): remember its row
        // by address, re-checked against the content because a freed string's address comes back.
        // `$object instanceof $type` per callback type per resolved binding is 9% of a Laravel request.
        $out .= "  %hp = ptrtoint ptr %name to i64\n";
        $out .= "  %hs4 = lshr i64 %hp, 4\n";
        $out .= "  %hs12 = lshr i64 %hp, 12\n";
        $out .= "  %hx = xor i64 %hs4, %hs12\n";
        $out .= "  %mi = and i64 %hx, 255\n";
        $out .= "  %kp = getelementptr inbounds [256 x ptr], ptr @__mir_isd_mk, i64 0, i64 %mi\n";
        $out .= "  %vp = getelementptr inbounds [256 x i64], ptr @__mir_isd_mv, i64 0, i64 %mi\n";
        $out .= "  %k = load ptr, ptr %kp\n";
        $out .= "  %kq = icmp eq ptr %k, %name\n";
        $out .= "  br i1 %kq, label %memo, label %loop\n";
        $out .= "memo:\n";
        $out .= "  %mv = load i64, ptr %vp\n";
        $out .= '  %mnp = getelementptr inbounds [' . (string)$ln . " x ptr], ptr @__mir_isd_names, i64 0, i64 %mv\n";
        $out .= "  %mc = load ptr, ptr %mnp\n";
        $out .= "  %mcmp = call i32 @__mir_name_icmp(ptr %name, ptr %mc)\n";
        $out .= "  %mok = icmp eq i32 %mcmp, 0\n";
        $out .= "  br i1 %mok, label %memohit, label %loop\n";
        $out .= "memohit:\n  ret i64 %mv\n";
        $out .= "loop:\n";
        $out .= "  %blo = phi i64 [0, %strip], [0, %memo], [%blo2, %next]\n";
        $out .= '  %bhi = phi i64 [' . (string)$n . ", %strip], [" . (string)$n . ", %memo], [%bhi2, %next]\n";
        $out .= "  %done = icmp sge i64 %blo, %bhi\n";
        $out .= "  br i1 %done, label %miss, label %body\n";
        $out .= "body:\n";
        $out .= "  %bsum = add i64 %blo, %bhi\n";
        $out .= "  %i = lshr i64 %bsum, 1\n";
        $out .= '  %np = getelementptr inbounds [' . (string)$ln . " x ptr], ptr @__mir_isd_names, i64 0, i64 %i\n";
        $out .= "  %cand = load ptr, ptr %np\n";
        $out .= "  %c = call i32 @__mir_name_icmp(ptr %name, ptr %cand)\n";
        $out .= "  %eq = icmp eq i32 %c, 0\n";
        $out .= "  br i1 %eq, label %hit, label %next\n";
        $out .= "next:\n";
        $out .= "  %blt = icmp slt i32 %c, 0\n";
        $out .= "  %i1 = add i64 %i, 1\n";
        $out .= "  %bhi2 = select i1 %blt, i64 %i, i64 %bhi\n";
        $out .= "  %blo2 = select i1 %blt, i64 %blo, i64 %i1\n";
        $out .= "  br label %loop\n";
        $out .= "hit:\n";
        $out .= "  store i64 %i, ptr %vp\n";
        $out .= "  store ptr %name, ptr %kp\n";
        $out .= "  ret i64 %i\n";
        $out .= "miss:\n  ret i64 -1\n}\n";
        // The declared spelling of a runtime class name, null when no class has it: what `new $name` needs.
        $out .= 'define ptr @' . $this->mirHelperSym('__mir_class_canon') . "(ptr %name0) {\n";
        $out .= "entry:\n";
        $out .= '  %i = call i64 ' . $find . "(ptr %name0)\n";
        $out .= "  %none = icmp slt i64 %i, 0\n";
        $out .= "  br i1 %none, label %miss, label %hit\n";
        $out .= "hit:\n";
        $out .= '  %np = getelementptr inbounds [' . (string)$ln . " x ptr], ptr @__mir_isd_names, i64 0, i64 %i\n";
        $out .= "  %cand = load ptr, ptr %np\n";
        $out .= "  ret ptr %cand\n";
        $out .= "miss:\n  ret ptr null\n}\n";
        $out .= 'define i64 @' . $this->mirHelperSym('__mir_isa_dyn') . "(i64 %cid, ptr %name0, i64 %strict) {\n";
        $out .= "entry:\n";
        $out .= '  %i = call i64 ' . $find . "(ptr %name0)\n";
        $out .= "  %none = icmp slt i64 %i, 0\n";
        $out .= "  br i1 %none, label %miss, label %found\n";
        $out .= "found:\n";
        $out .= '  %op = getelementptr inbounds [' . (string)$ln . " x i64], ptr @__mir_isd_own, i64 0, i64 %i\n";
        $out .= "  %own = load i64, ptr %op\n";
        $out .= "  %isown = icmp eq i64 %cid, %own\n";
        $out .= "  %strictb = icmp ne i64 %strict, 0\n";
        $out .= "  %refuse = and i1 %isown, %strictb\n";
        $out .= "  br i1 %refuse, label %miss, label %range\n";
        $out .= "range:\n";
        $out .= '  %lop = getelementptr inbounds [' . (string)($n + 1) . " x i64], ptr @__mir_isd_off, i64 0, i64 %i\n";
        $out .= "  %lo = load i64, ptr %lop\n";
        $out .= "  %ip1 = add i64 %i, 1\n";
        $out .= '  %hip = getelementptr inbounds [' . (string)($n + 1) . " x i64], ptr @__mir_isd_off, i64 0, i64 %ip1\n";
        $out .= "  %hi = load i64, ptr %hip\n";
        $out .= "  br label %idloop\n";
        $out .= "idloop:\n";
        $out .= "  %j = phi i64 [%lo, %range], [%j1, %idnext]\n";
        $out .= "  %jdone = icmp sge i64 %j, %hi\n";
        $out .= "  br i1 %jdone, label %miss, label %idbody\n";
        $out .= "idbody:\n";
        $out .= '  %ipp = getelementptr inbounds [' . (string)$lm . " x i64], ptr @__mir_isd_ids, i64 0, i64 %j\n";
        $out .= "  %id = load i64, ptr %ipp\n";
        $out .= "  %ideq = icmp eq i64 %id, %cid\n";
        $out .= "  br i1 %ideq, label %hit, label %idnext\n";
        $out .= "idnext:\n";
        $out .= "  %j1 = add i64 %j, 1\n";
        $out .= "  br label %idloop\n";
        $out .= "hit:\n";
        $out .= "  ret i64 1\n";
        $out .= "miss:\n";
        $out .= "  ret i64 0\n}\n";
        // The same relation keyed by the target's class ID: `$x instanceof $obj`.
        $out .= 'define i64 @' . $this->mirHelperSym('__mir_isa_dyn_id') . "(i64 %cid, i64 %tcid, i64 %strict) {\n";
        $out .= "entry:\n";
        $out .= "  br label %loop\n";
        $out .= "loop:\n";
        $out .= "  %i = phi i64 [0, %entry], [%i1, %next]\n";
        $out .= '  %done = icmp sge i64 %i, ' . (string)$n . "\n";
        $out .= "  br i1 %done, label %miss, label %body\n";
        $out .= "body:\n";
        $out .= '  %op = getelementptr inbounds [' . (string)$ln . " x i64], ptr @__mir_isd_own, i64 0, i64 %i\n";
        $out .= "  %own = load i64, ptr %op\n";
        $out .= "  %eq = icmp eq i64 %own, %tcid\n";
        $out .= "  br i1 %eq, label %found, label %next\n";
        $out .= "next:\n";
        $out .= "  %i1 = add i64 %i, 1\n";
        $out .= "  br label %loop\n";
        $out .= "found:\n";
        $out .= "  %isown = icmp eq i64 %cid, %tcid\n";
        $out .= "  %strictb = icmp ne i64 %strict, 0\n";
        $out .= "  %refuse = and i1 %isown, %strictb\n";
        $out .= "  br i1 %refuse, label %miss, label %range\n";
        $out .= "range:\n";
        $out .= '  %lop = getelementptr inbounds [' . (string)($n + 1) . " x i64], ptr @__mir_isd_off, i64 0, i64 %i\n";
        $out .= "  %lo = load i64, ptr %lop\n";
        $out .= "  %ip1 = add i64 %i, 1\n";
        $out .= '  %hip = getelementptr inbounds [' . (string)($n + 1) . " x i64], ptr @__mir_isd_off, i64 0, i64 %ip1\n";
        $out .= "  %hi = load i64, ptr %hip\n";
        $out .= "  br label %idloop\n";
        $out .= "idloop:\n";
        $out .= "  %j = phi i64 [%lo, %range], [%j1, %idnext]\n";
        $out .= "  %jdone = icmp sge i64 %j, %hi\n";
        $out .= "  br i1 %jdone, label %miss, label %idbody\n";
        $out .= "idbody:\n";
        $out .= '  %ipp = getelementptr inbounds [' . (string)$lm . " x i64], ptr @__mir_isd_ids, i64 0, i64 %j\n";
        $out .= "  %id = load i64, ptr %ipp\n";
        $out .= "  %ideq = icmp eq i64 %id, %cid\n";
        $out .= "  br i1 %ideq, label %hit, label %idnext\n";
        $out .= "idnext:\n";
        $out .= "  %j1 = add i64 %j, 1\n";
        $out .= "  br label %idloop\n";
        $out .= "hit:\n";
        $out .= "  ret i64 1\n";
        $out .= "miss:\n";
        $out .= "  ret i64 0\n}\n";
        $this->libcExtra['strcasecmp'] = 'declare i32 @strcasecmp(ptr, ptr)';
        $this->rt->needsStrcmp = true;
        return $out;
    }

    /**
     * Intern `[class, member]` pairs as parallel `ptr` row lists, SORTED the way {@see memberExistsTable}
     * searches: by the class name lower-cased, then by the member (lower-cased when `$foldMember`).
     * Returns the row count.
     *
     * @param string[][] $pairs
     */
    private function memberRowsSorted(array $pairs, bool $foldMember, string &$clsRows, string &$memRows): int
    {
        $keyed = [];
        foreach ($pairs as $i => $p) {
            $keyed[] = [\strtolower($p[0]) . "\0" . ($foldMember ? \strtolower($p[1]) : $p[1]), $i];
        }
        \usort($keyed, fn (array $x, array $y): int => \strcmp($x[0], $y[0]));
        $n = 0;
        foreach ($keyed as $k) {
            $p = $pairs[$k[1]];
            if ($n > 0) { $clsRows .= ', '; $memRows .= ', '; }
            $clsRows .= 'ptr ' . $this->litStr($p[0]);
            $memRows .= 'ptr ' . $this->litStr($p[1]);
            $n = $n + 1;
        }
        return $n;
    }

    private function classMethodsTable(string $cls, string $start, string $cnt, string $mem, int $n, int $total): string
    {
        $len = $n > 0 ? $n : 1;
        $mlen = $total > 0 ? $total : 1;
        $L = (string)$len;
        $out = $this->nameIcmpFn() . '@__mir_gcm_cls = internal constant [' . $L . ' x ptr] [' . ($n > 0 ? $cls : 'ptr null') . "]\n";
        $out .= '@__mir_gcm_start = internal constant [' . $L . ' x i64] [' . ($n > 0 ? $start : 'i64 0') . "]\n";
        $out .= '@__mir_gcm_cnt = internal constant [' . $L . ' x i64] [' . ($n > 0 ? $cnt : 'i64 0') . "]\n";
        $out .= '@__mir_gcm_mem = internal constant [' . (string)$mlen . ' x ptr] [' . ($total > 0 ? $mem : 'ptr null') . "]\n";
        $out .= "define ptr @__mir_class_methods(ptr %cls) {\n";
        $out .= "entry:\n";
        $out .= "  %cnull = icmp eq ptr %cls, null\n";
        $out .= "  br i1 %cnull, label %miss, label %loop\n";
        $out .= "loop:\n";
        $out .= "  %lo = phi i64 [0, %entry], [%lo2, %next]\n";
        $out .= "  %hi = phi i64 [" . (string)$n . ", %entry], [%hi2, %next]\n";
        $out .= "  %done = icmp sge i64 %lo, %hi\n";
        $out .= "  br i1 %done, label %miss, label %body\n";
        $out .= "body:\n";
        $out .= "  %sum = add i64 %lo, %hi\n";
        $out .= "  %mid = lshr i64 %sum, 1\n";
        $out .= '  %cp = getelementptr inbounds [' . $L . " x ptr], ptr @__mir_gcm_cls, i64 0, i64 %mid\n";
        $out .= "  %ccand = load ptr, ptr %cp\n";
        $out .= "  %cc = call i32 @__mir_name_icmp(ptr %cls, ptr %ccand)\n";
        $out .= "  %ceq = icmp eq i32 %cc, 0\n";
        $out .= "  br i1 %ceq, label %hit, label %cdir\n";
        $out .= "cdir:\n";
        $out .= "  %clt = icmp slt i32 %cc, 0\n";
        $out .= "  %mid1 = add i64 %mid, 1\n";
        $out .= "  %hiC = select i1 %clt, i64 %mid, i64 %hi\n";
        $out .= "  %loC = select i1 %clt, i64 %lo, i64 %mid1\n";
        $out .= "  br label %next\n";
        $out .= "next:\n";
        $out .= "  %lo2 = phi i64 [%loC, %cdir]\n";
        $out .= "  %hi2 = phi i64 [%hiC, %cdir]\n";
        $out .= "  br label %loop\n";
        $out .= "hit:\n";
        $out .= '  %sp = getelementptr inbounds [' . $L . " x i64], ptr @__mir_gcm_start, i64 0, i64 %mid\n";
        $out .= "  %s0 = load i64, ptr %sp\n";
        $out .= '  %np = getelementptr inbounds [' . $L . " x i64], ptr @__mir_gcm_cnt, i64 0, i64 %mid\n";
        $out .= "  %nm = load i64, ptr %np\n";
        $out .= "  %a0 = call ptr @__mir_array_alloc(i64 %nm)\n";
        $out .= "  br label %fill\n";
        $out .= "fill:\n";
        $out .= "  %i = phi i64 [0, %hit], [%i1, %fbody]\n";
        $out .= "  %a = phi ptr [%a0, %hit], [%a1, %fbody]\n";
        $out .= "  %fd = icmp sge i64 %i, %nm\n";
        $out .= "  br i1 %fd, label %fend, label %fbody\n";
        $out .= "fbody:\n";
        $out .= "  %ix = add i64 %s0, %i\n";
        $out .= '  %mp = getelementptr inbounds [' . (string)$mlen . " x ptr], ptr @__mir_gcm_mem, i64 0, i64 %ix\n";
        $out .= "  %mn = load ptr, ptr %mp\n";
        $out .= "  %bx = call i64 @__manticore_box_ptr(ptr %mn)\n";
        $out .= "  %a1 = call ptr @__mir_array_append(ptr %a, i64 %bx)\n";
        $out .= "  %i1 = add i64 %i, 1\n";
        $out .= "  br label %fill\n";
        $out .= "fend:\n";
        $out .= "  ret ptr %a\n";
        $out .= "miss:\n";
        $out .= "  %e = call ptr @__mir_array_alloc(i64 0)\n";
        $out .= "  ret ptr %e\n}\n";
        $this->rt->needsStrcmp = true;
        return $out;
    }
    private function memberExistsTable(string $prefix, string $fn, string $clsRows,
                                       string $memRows, int $n, string $cmp): string
    {
        $len = $n > 0 ? $n : 1;
        $cls = '@__mir_' . $prefix . '_cls';
        $mem = '@__mir_' . $prefix . '_mem';
        $out = $this->nameIcmpFn() . $cls . ' = internal constant [' . (string)$len . ' x ptr] ['
             . ($n > 0 ? $clsRows : 'ptr null') . "]\n";
        $out .= $mem . ' = internal constant [' . (string)$len . ' x ptr] ['
             . ($n > 0 ? $memRows : 'ptr null') . "]\n";
        // The rows are sorted by (class lower-cased, member — lower-cased when `$cmp` folds case).
        // Two searches: the class's run of rows, remembered by the name's address (re-checked by
        // content, a freed string's address comes back), then the member inside it. One search over
        // both compared the long shared namespace prefixes on every probe, 15% of a Laravel request.
        $mk = '@__mir_' . $prefix . '_mk';
        $mlo = '@__mir_' . $prefix . '_mlo';
        $mhi = '@__mir_' . $prefix . '_mhi';
        $rowOf = fn (string $tab, string $reg, string $idx): string =>
            '  ' . $reg . ' = getelementptr inbounds [' . (string)$len . ' x ptr], ptr ' . $tab . ', i64 0, i64 ' . $idx . "\n";
        $out .= $mk . " = internal global [256 x ptr] zeroinitializer\n";
        $out .= $mlo . " = internal global [256 x i64] zeroinitializer\n";
        $out .= $mhi . " = internal global [256 x i64] zeroinitializer\n";
        $out .= 'define i64 @' . $fn . "(ptr %cls, ptr %m) {\n";
        $out .= "entry:\n";
        $out .= "  %cnull = icmp eq ptr %cls, null\n";
        $out .= "  %mnull = icmp eq ptr %m, null\n";
        $out .= "  %anynull = or i1 %cnull, %mnull\n";
        $out .= "  br i1 %anynull, label %miss, label %memo\n";
        $out .= "memo:\n";
        $out .= "  %hp = ptrtoint ptr %cls to i64\n";
        $out .= "  %hs4 = lshr i64 %hp, 4\n";
        $out .= "  %hs12 = lshr i64 %hp, 12\n";
        $out .= "  %hx = xor i64 %hs4, %hs12\n";
        $out .= "  %mi = and i64 %hx, 255\n";
        $out .= '  %kp = getelementptr inbounds [256 x ptr], ptr ' . $mk . ", i64 0, i64 %mi\n";
        $out .= '  %lp = getelementptr inbounds [256 x i64], ptr ' . $mlo . ", i64 0, i64 %mi\n";
        $out .= '  %up = getelementptr inbounds [256 x i64], ptr ' . $mhi . ", i64 0, i64 %mi\n";
        $out .= "  %k = load ptr, ptr %kp\n";
        $out .= "  %kq = icmp eq ptr %k, %cls\n";
        $out .= "  br i1 %kq, label %chk, label %cfind\n";
        $out .= "chk:\n";
        $out .= "  %ml = load i64, ptr %lp\n";
        $out .= "  %mh = load i64, ptr %up\n";
        $out .= $rowOf($cls, '%mcp', '%ml');
        $out .= "  %mc = load ptr, ptr %mcp\n";
        $out .= "  %mcc = call i32 @__mir_name_icmp(ptr %cls, ptr %mc)\n";
        $out .= "  %mok = icmp eq i32 %mcc, 0\n";
        $out .= "  br i1 %mok, label %search, label %cfind\n";
        // first row of the class
        $out .= "cfind:\n  br label %low\n";
        $out .= "low:\n";
        $out .= "  %alo = phi i64 [0, %cfind], [%alo2, %lownext]\n";
        $out .= "  %ahi = phi i64 [" . (string)$n . ", %cfind], [%ahi2, %lownext]\n";
        $out .= "  %adone = icmp sge i64 %alo, %ahi\n";
        $out .= "  br i1 %adone, label %lowdone, label %lownext\n";
        $out .= "lownext:\n";
        $out .= "  %asum = add i64 %alo, %ahi\n";
        $out .= "  %amid = lshr i64 %asum, 1\n";
        $out .= $rowOf($cls, '%acp', '%amid');
        $out .= "  %ac = load ptr, ptr %acp\n";
        $out .= "  %acc = call i32 @__mir_name_icmp(ptr %cls, ptr %ac)\n";
        $out .= "  %ale = icmp sle i32 %acc, 0\n";
        $out .= "  %amid1 = add i64 %amid, 1\n";
        $out .= "  %ahi2 = select i1 %ale, i64 %amid, i64 %ahi\n";
        $out .= "  %alo2 = select i1 %ale, i64 %alo, i64 %amid1\n";
        $out .= "  br label %low\n";
        $out .= "lowdone:\n";
        $out .= '  %inr = icmp slt i64 %alo, ' . (string)$n . "\n";
        $out .= "  br i1 %inr, label %lowchk, label %miss\n";
        $out .= "lowchk:\n";
        $out .= $rowOf($cls, '%fcp', '%alo');
        $out .= "  %fc = load ptr, ptr %fcp\n";
        $out .= "  %fcc = call i32 @__mir_name_icmp(ptr %cls, ptr %fc)\n";
        $out .= "  %fok = icmp eq i32 %fcc, 0\n";
        $out .= "  br i1 %fok, label %upper, label %miss\n";
        // one past its last row
        $out .= "upper:\n  br label %up0\n";
        $out .= "up0:\n";
        $out .= "  %blo = phi i64 [%alo, %upper], [%blo2, %upnext]\n";
        $out .= "  %bhi = phi i64 [" . (string)$n . ", %upper], [%bhi2, %upnext]\n";
        $out .= "  %bdone = icmp sge i64 %blo, %bhi\n";
        $out .= "  br i1 %bdone, label %updone, label %upnext\n";
        $out .= "upnext:\n";
        $out .= "  %bsum = add i64 %blo, %bhi\n";
        $out .= "  %bmid = lshr i64 %bsum, 1\n";
        $out .= $rowOf($cls, '%bcp', '%bmid');
        $out .= "  %bc = load ptr, ptr %bcp\n";
        $out .= "  %bcc = call i32 @__mir_name_icmp(ptr %cls, ptr %bc)\n";
        $out .= "  %blt = icmp slt i32 %bcc, 0\n";
        $out .= "  %bmid1 = add i64 %bmid, 1\n";
        $out .= "  %bhi2 = select i1 %blt, i64 %bmid, i64 %bhi\n";
        $out .= "  %blo2 = select i1 %blt, i64 %blo, i64 %bmid1\n";
        $out .= "  br label %up0\n";
        $out .= "updone:\n";
        $out .= "  store i64 %alo, ptr %lp\n";
        $out .= "  store i64 %blo, ptr %up\n";
        $out .= "  store ptr %cls, ptr %kp\n";
        $out .= "  br label %search\n";
        // the member inside the class's rows
        $out .= "search:\n";
        $out .= "  %slo = phi i64 [%ml, %chk], [%alo, %updone]\n";
        $out .= "  %shi = phi i64 [%mh, %chk], [%blo, %updone]\n";
        $out .= "  br label %loop\n";
        $out .= "loop:\n";
        $out .= "  %lo = phi i64 [%slo, %search], [%lo2, %next]\n";
        $out .= "  %hi = phi i64 [%shi, %search], [%hi2, %next]\n";
        $out .= "  %done = icmp sge i64 %lo, %hi\n";
        $out .= "  br i1 %done, label %miss, label %next\n";
        $out .= "next:\n";
        $out .= "  %sum = add i64 %lo, %hi\n";
        $out .= "  %mid = lshr i64 %sum, 1\n";
        $out .= $rowOf($mem, '%mp', '%mid');
        $out .= "  %mcand = load ptr, ptr %mp\n";
        $out .= '  %c = call i32 @' . $cmp . "(ptr %m, ptr %mcand)\n";
        $out .= "  %eq = icmp eq i32 %c, 0\n";
        $out .= "  %lt = icmp slt i32 %c, 0\n";
        $out .= "  %mid1 = add i64 %mid, 1\n";
        $out .= "  %hi2 = select i1 %lt, i64 %mid, i64 %hi\n";
        $out .= "  %lo2 = select i1 %lt, i64 %lo, i64 %mid1\n";
        $out .= "  br i1 %eq, label %hit, label %loop\n";
        $out .= "hit:\n";
        $out .= "  ret i64 1\n";
        $out .= "miss:\n";
        $out .= "  ret i64 0\n}\n";
        $this->libcExtra['strcasecmp'] = 'declare i32 @strcasecmp(ptr, ptr)';
        $this->rt->needsStrcmp = true;
        return $out;
    }

    /**
     * `return $local` of a by-ref function where `$local` is a plain frame slot:
     * its alloca dies with the frame, so the caller would read a dead address.
     * Hand back the address of a heap box with a count on the value instead: the
     * local's own when the return moves it (`$moved`), a new one otherwise. The
     * box has no holder (rc 0): a value reader takes it over
     * ({@see EmitLlvmMemory::byRefReturnReadIr}), a `$r = &f()` keeps it.
     * Null when the slot is not a plain stack local.
     */
    private function byRefLocalReturnBox(Node $v, string $moved): ?string
    {
        if ($v->kind !== Node::KIND_LOAD_LOCAL) { return null; }
        $name = $this->asLoadLocalNode($v)->name;
        if (!isset($this->locals->slots[$name]) || isset($this->locals->refLocals[$name])
            || $this->byRefGlobalCellOf($name) !== '') { return null; }
        $val = $this->ssa->allocReg();
        $out = '  ' . $val . ' = load i64, ptr ' . $this->locals->slots[$name] . "\n";
        if ($moved !== $name || !isset($this->frame->ownLocals[$name])) { $out .= $this->byRefValueCopyRetainIr($val, $v->type); }
        $this->rt->needsRefCells = true;
        $box = $this->ssa->allocReg();
        $out .= '  ' . $box . ' = call ptr @__mir_ref_new(i64 ' . $val . ")\n";
        $rcp = $this->ssa->allocReg();
        $out .= '  ' . $rcp . ' = getelementptr inbounds i8, ptr ' . $box . ', i64 ' . (string)\Compile\MemoryAbi::REF_RC_OFFSET . "\n";
        $out .= '  store i64 0, ptr ' . $rcp . "\n";
        $addr = $this->ssa->allocReg();
        $out .= '  ' . $addr . ' = ptrtoint ptr ' . $box . " to i64\n";
        $this->lastValue = $addr;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** What a box holds before any store: null for a cell, which would read the word 0 as float 0.0. */
    private function emptyBoxWord(string $name): string
    {
        $k = ($this->locals->byRefCaptured[$name] ?? null)?->kind;
        return isset($this->locals->refCellTargets[$name]) || $k === Type::KIND_CELL || $k === Type::KIND_UNKNOWN
            ? (string)\Compile\MemoryAbi::CELL_NULL : '0';
    }

    /**
     * A reference box for local `$name` holding `$init`, with this frame as its
     * first holder: the slot gets the box (the local is a refLocal from here
     * on) and a second alloca keeps it, so the exit release still finds the
     * box after `$name = &$other` rebinds the slot.
     */
    private function newOwnedBoxIr(string $name, string $init): string
    {
        $box = $this->ssa->allocReg();
        $out = '  ' . $box . ' = call ptr @__mir_ref_new(i64 ' . $init . ")\n";
        $bi = $this->ssa->allocReg();
        $out .= '  ' . $bi . ' = ptrtoint ptr ' . $box . " to i64\n";
        $out .= '  store i64 ' . $bi . ', ptr ' . $this->locals->slots[$name] . "\n";
        $own = $this->ssa->allocReg();
        $out .= '  ' . $own . " = alloca ptr\n";
        $out .= '  store ptr ' . $box . ', ptr ' . $own . "\n";
        $this->locals->refLocals[$name] = true;
        $this->locals->ownedBoxes[$name] = $own;
        return $out;
    }

    /**
     * Give back this frame's count on every box it made
     * ({@see newOwnedBoxIr}): the last holder drops the value by the local's
     * own flavor and frees the box. A local the return VALUE may alias
     * ({@see returnedLocalNames}) first hands the caller a count on the value
     * it reads, which is the transfer a plain local makes by skipping its
     * release. Not in a generator (its frame outlives the call) nor on a by-ref
     * return (the caller receives the box's address).
     *
     * @param array<string,bool> $exempt
     */
    private function emitOwnedBoxReleases(array $exempt): string
    {
        if ($this->gen->inGenerator || $this->frame->returnsByRef) { return ''; }
        $out = $this->byRefParamWriteBackIr();
        $given = 0;
        foreach ($this->locals->ownedBoxes as $name => $_) {
            $given = $given + 1;
            $out .= $this->ehLeaveMark($this->ownedBoxReleaseIr($name, isset($exempt[$name])), $given);
        }
        foreach ($this->locals->elemRefBoxes as $ename => $eo) {
            $eb = $this->ssa->allocReg();
            $given = $given + 1;
            $out .= $this->ehLeaveMark('  ' . $eb . ' = load ptr, ptr ' . $eo . "\n"
                . '  call void @__mir_ref_release(ptr ' . $eb . ")\n", $given);
        }
        if ($this->frame->holdsEnv) { $out .= $this->envReleaseIr(); }
        return $out;
    }

    /** A closure body's count on its own env ({@see \Compile\Mir\ClosureEnvHold}), inline: it runs on every call. */
    private function envHoldIr(): string
    {
        $this->rt->needsClosureRc = true;
        $rp = $this->ssa->allocReg();
        $c = $this->ssa->allocReg();
        $imm = $this->ssa->allocReg();
        $c1 = $this->ssa->allocReg();
        $nc = $this->ssa->allocReg();
        return '  ' . $rp . ' = getelementptr inbounds i8, ptr %env, i64 ' . (string)\Compile\MemoryAbi::STRING_RC_OFFSET . "\n"
            . '  ' . $c . ' = load i64, ptr ' . $rp . "\n"
            . '  ' . $imm . ' = icmp slt i64 ' . $c . ", 0\n"
            . '  ' . $c1 . ' = add i64 ' . $c . ", 1\n"
            . '  ' . $nc . ' = select i1 ' . $imm . ', i64 ' . $c . ', i64 ' . $c1 . "\n"
            . '  store i64 ' . $nc . ', ptr ' . $rp . "\n";
    }

    /** {@see envHoldIr} given back: only the last count takes the call. */
    private function envReleaseIr(): string
    {
        $rp = $this->ssa->allocReg();
        $c = $this->ssa->allocReg();
        $shared = $this->ssa->allocReg();
        $c1 = $this->ssa->allocReg();
        $decL = $this->ssa->allocLabel('env.dec');
        $relL = $this->ssa->allocLabel('env.rel');
        $endL = $this->ssa->allocLabel('env.end');
        return '  ' . $rp . ' = getelementptr inbounds i8, ptr %env, i64 ' . (string)\Compile\MemoryAbi::STRING_RC_OFFSET . "\n"
            . '  ' . $c . ' = load i64, ptr ' . $rp . "\n"
            . '  ' . $shared . ' = icmp sgt i64 ' . $c . ", 1\n"
            . '  br i1 ' . $shared . ', label %' . $decL . ', label %' . $relL . "\n"
            . $decL . ":\n"
            . '  ' . $c1 . ' = sub i64 ' . $c . ", 1\n"
            . '  store i64 ' . $c1 . ', ptr ' . $rp . "\n"
            . '  br label %' . $endL . "\n"
            . $relL . ":\n  call void @__mir_closure_release(ptr %env)\n"
            . '  br label %' . $endL . "\n"
            . $endL . ":\n";
    }

    /**
     * One `alloca ptr` (null) per local a `$name = &$a[$k]` binds: the frame's
     * count on the element's reference box ({@see EmitLlvmObjects::emitRefAddr}),
     * released on every exit and on each rebinding. Not in a generator (its
     * locals live in the frame and it keeps the address alias).
     */
    private function emitElemRefBoxSlots(Node $body): string
    {
        $this->locals->elemRefBoxes = [];
        $this->locals->elemRefTargets = [];
        if ($this->gen->inGenerator) { return ''; }
        $this->locals->collectElemRefTargets($body);
        $out = '';
        foreach ($this->locals->elemRefTargets as $ename => $_) {
            if (!isset($this->locals->slots[$ename])) { continue; }
            $o = $this->ssa->allocReg();
            $out .= '  ' . $o . " = alloca ptr\n";
            $out .= '  store ptr null, ptr ' . $o . "\n";
            $this->locals->elemRefBoxes[$ename] = $o;
        }
        if ($out !== '') { $this->rt->needsRefCells = true; }
        return $out;
    }

    /** This frame's count on `$name`'s box, given back; `$handOut` first takes
     *  a count on the value for the caller ({@see emitOwnedBoxReleases}). */
    private function ownedBoxReleaseIr(string $name, bool $handOut): string
    {
        $flavor = $this->ownedBoxFlavor($name);
        $bp = $this->ssa->allocReg();
        $out = '  ' . $bp . ' = load ptr, ptr ' . $this->locals->ownedBoxes[$name] . "\n";
        if ($handOut && $flavor !== '') {
            $kv = $this->ssa->allocReg();
            $out .= '  ' . $kv . ' = load i64, ptr ' . $bp . "\n";
            $out .= $this->rcRetainReg($kv, $flavor);
        }
        $last = $this->ssa->allocReg();
        $out .= '  ' . $last . ' = call i1 @__mir_ref_unref(ptr ' . $bp . ")\n";
        $dropL = $this->ssa->allocLabel('refbox.drop');
        $doneL = $this->ssa->allocLabel('refbox.done');
        $out .= '  br i1 ' . $last . ', label %' . $dropL . ', label %' . $doneL . "\n";
        $out .= $dropL . ":\n";
        if ($flavor !== '') {
            $v = $this->ssa->allocReg();
            $out .= '  ' . $v . ' = load i64, ptr ' . $bp . "\n";
            $out .= $this->rcReleaseReg($v, $flavor);
        }
        $out .= '  call void @__mir_ref_free(ptr ' . $bp . ")\n";
        $out .= '  br label %' . $doneL . "\n";
        $out .= $doneL . ":\n";
        return $out;
    }

    /**
     * A by-ref PARAMETER a closure captures by reference (`function f(int &$n) {
     * $cb = function () use (&$n) {…}; }`). The capture packs the parameter's
     * address, and the caller's storage behind it — a scratch slot, an element,
     * a property — need not outlive the call, while the closure may. Unless that
     * storage already is a reference box (then the frame takes a count on it and
     * shares it), the value moves into a box of the frame's own for the call:
     * the body and every capture read and write the box, and each exit — the
     * unwind included — writes its value back to the caller's address
     * ({@see byRefParamWriteBackIr}). A closure that outlives the call keeps the
     * box; the caller's later writes are not seen by it.
     */
    private function boxCapturedByRefParamIr(string $name): string
    {
        $flavor = $this->ownedBoxFlavor($name);
        $slot = $this->locals->slots[$name];
        $own = $this->ssa->allocReg();
        $wa = $this->ssa->allocReg();
        $wb = $this->ssa->allocReg();
        $out = '  ' . $own . " = alloca ptr\n  " . $wa . " = alloca ptr\n  " . $wb . " = alloca ptr\n";
        $pi = $this->ssa->allocReg();
        $out .= '  ' . $pi . ' = load i64, ptr ' . $slot . "\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = inttoptr i64 ' . $pi . " to ptr\n";
        $isb = $this->ssa->allocReg();
        $out .= '  ' . $isb . ' = call i1 @__mir_ref_is_box(ptr ' . $p . ")\n";
        $shL = $this->ssa->allocLabel('bprm.share');
        $cpL = $this->ssa->allocLabel('bprm.copy');
        $jL = $this->ssa->allocLabel('bprm.join');
        $out .= '  br i1 ' . $isb . ', label %' . $shL . ', label %' . $cpL . "\n";
        $out .= $shL . ":\n";
        $out .= '  call void @__mir_ref_retain(ptr ' . $p . ")\n";
        $out .= '  store ptr ' . $p . ', ptr ' . $own . "\n";
        $out .= '  store ptr null, ptr ' . $wa . "\n  store ptr null, ptr " . $wb . "\n";
        $out .= '  br label %' . $jL . "\n";
        $out .= $cpL . ":\n";
        $v = $this->ssa->allocReg();
        $out .= '  ' . $v . ' = load i64, ptr ' . $p . "\n";
        if ($flavor !== '') { $out .= $this->rcRetainReg($v, $flavor); }
        $bx = $this->ssa->allocReg();
        $out .= '  ' . $bx . ' = call ptr @__mir_ref_new(i64 ' . $v . ")\n";
        // One count for the frame's box ({@see ownedBoxReleaseIr}), one the write-back gives back.
        $out .= '  call void @__mir_ref_retain(ptr ' . $bx . ")\n";
        $out .= '  store ptr ' . $bx . ', ptr ' . $own . "\n";
        $out .= '  store ptr ' . $p . ', ptr ' . $wa . "\n  store ptr " . $bx . ', ptr ' . $wb . "\n";
        $bi = $this->ssa->allocReg();
        $out .= '  ' . $bi . ' = ptrtoint ptr ' . $bx . " to i64\n";
        $out .= '  store i64 ' . $bi . ', ptr ' . $slot . "\n";
        $out .= '  br label %' . $jL . "\n";
        $out .= $jL . ":\n";
        $this->locals->ownedBoxes[$name] = $own;
        $this->locals->byRefParamWb[$name] = [$wa, $wb];
        $this->rt->needsRefCells = true;
        return $out;
    }

    /** Each {@see boxCapturedByRefParamIr} box's value written back to the caller's address, and its count given back. */
    private function byRefParamWriteBackIr(): string
    {
        $out = '';
        foreach ($this->locals->byRefParamWb as $name => $pair) {
            $flavor = $this->ownedBoxFlavor($name);
            $a = $this->ssa->allocReg();
            $out .= '  ' . $a . ' = load ptr, ptr ' . $pair[0] . "\n";
            $nn = $this->ssa->allocReg();
            $out .= '  ' . $nn . ' = icmp eq ptr ' . $a . ", null\n";
            $doL = $this->ssa->allocLabel('bprm.wb');
            $dnL = $this->ssa->allocLabel('bprm.wbdone');
            $out .= '  br i1 ' . $nn . ', label %' . $dnL . ', label %' . $doL . "\n";
            $out .= $doL . ":\n";
            $b = $this->ssa->allocReg();
            $out .= '  ' . $b . ' = load ptr, ptr ' . $pair[1] . "\n";
            $nv = $this->ssa->allocReg();
            $out .= '  ' . $nv . ' = load i64, ptr ' . $b . "\n";
            $ov = $this->ssa->allocReg();
            $out .= '  ' . $ov . ' = load i64, ptr ' . $a . "\n";
            if ($flavor !== '') { $out .= $this->rcRetainReg($nv, $flavor); }
            $out .= '  store i64 ' . $nv . ', ptr ' . $a . "\n";
            if ($flavor !== '') { $out .= $this->rcReleaseReg($ov, $flavor); }
            $last = $this->ssa->allocReg();
            $out .= '  ' . $last . ' = call i1 @__mir_ref_unref(ptr ' . $b . ")\n";
            $drL = $this->ssa->allocLabel('bprm.drop');
            $out .= '  br i1 ' . $last . ', label %' . $drL . ', label %' . $dnL . "\n";
            $out .= $drL . ":\n";
            if ($flavor !== '') {
                $lv = $this->ssa->allocReg();
                $out .= '  ' . $lv . ' = load i64, ptr ' . $b . "\n";
                $out .= $this->rcReleaseReg($lv, $flavor);
            }
            $out .= '  call void @__mir_ref_free(ptr ' . $b . ")\n";
            $out .= '  br label %' . $dnL . "\n";
            $out .= $dnL . ":\n";
        }
        return $out;
    }

    /** A conditionally rebound local lives in a box from entry, as a by-ref captured one does; a by-ref
     *  param (already a refLocal) holds the caller's address and stays as it is. */
    private function noteBoundRefLocals(Node $body): void
    {
        /** @var array<string, Type> $bound */
        $bound = [];
        LocalSlots::boundRefTypes($body, $bound);
        foreach ($bound as $name => $type) {
            if (isset($this->locals->refLocals[$name])) { continue; }
            $this->locals->noteByRefCaptured($name, $type);
        }
    }

    /** The flavor the value inside `$name`'s box is released with: a CELL for a
     *  ref-cell target (its slot is retyped), the local's own otherwise. */
    private function ownedBoxFlavor(string $name): string
    {
        if (isset($this->locals->refCellTargets[$name])) { return 'cell'; }
        $t = $this->locals->byRefCaptured[$name] ?? null;
        if ($t === null) { return ''; }
        return $this->boxValueFlavor($t);
    }

    /** {@see \Compile\Mir\Ownership::boxValueFlavor} */
    private function boxValueFlavor(Type $t): string { return $this->own->boxValueFlavor($t); }

    /**
     * A BY-VALUE parameter a storable reference points at (`function f($x) {
     * return [&$x]; }`) is boxed like any other local: the reference outlives
     * the frame, and pointing it at the stack slot handed the caller a cell
     * over dead memory. The incoming value moves into the box as a cell the
     * box co-owns (the argument itself stays the caller's). A by-ref parameter
     * already holds the caller's address and is left alone.
     */
    private function boxRefCellParamIr(string $name, ?FunctionDef $fn): string
    {
        $pt = null;
        $copied = false;
        foreach ($fn->params ?? [] as $p) {
            if ($p->name !== $name) { continue; }
            $pt = $p->type;
            // An array copied on entry is already the frame's own count, which the box takes over.
            $copied = \Compile\Mir\VecCopyOnAssign::paramCopiedOnEntry($fn, $p, $this->frame->isClosure);
        }
        if ($pt === null || isset($this->locals->refLocals[$name])) { return ''; }
        if (!isset($this->locals->slots[$name])) { return ''; }
        $v = $this->ssa->allocReg();
        $out = '  ' . $v . ' = load i64, ptr ' . $this->locals->slots[$name] . "\n";
        $this->lastValue = $v;
        $this->lastValueType = 'i64';
        if ($pt->kind !== Type::KIND_CELL) {
            if ($pt->kind === Type::KIND_FLOAT) {
                $d = $this->ssa->allocReg();
                $out .= '  ' . $d . ' = bitcast i64 ' . $v . " to double\n";
                $this->lastValue = $d;
                $this->lastValueType = 'double';
            }
            $out .= $this->boxToCellShallow($pt);
            $out .= $this->coerceToI64();
        }
        $cv = $this->lastValue;
        $this->rt->needsRc = true;
        $this->rt->needsStrRc = true;
        if (!$copied) { $out .= '  call void @__mir_cell_retain(i64 ' . $cv . ")\n"; }
        $out .= $this->newOwnedBoxIr($name, $cv);
        $this->locals->refParamTypes[$name] = Type::cell();
        return $out;
    }

    /**
     * A BY-VALUE parameter a closure captures by reference (`function f(array
     * $a) { return function () use (&$a) {…}; }`) gets the heap box a local
     * gets: the closure outlives the frame, and capturing the stack slot's
     * address handed it dead memory (symfony LazyString::fromCallable's
     * `use (&$callback, &$arguments)` read a garbage pack). The box holds the
     * incoming word in the param's own representation, with a count of its own
     * (the argument stays the caller's). A by-ref parameter — a closure's own
     * by-ref capture included — already holds an address and is left alone.
     */
    private function boxByRefCapturedParamIr(\Compile\Mir\FunctionDef $fn, string $name): string
    {
        foreach ($fn->params as $p) {
            if ($p->name !== $name) { continue; }
            if ($p->byRef) { return ''; }
            $v = $this->ssa->allocReg();
            $out = '  ' . $v . ' = load i64, ptr ' . $this->locals->slots[$name] . "\n";
            // The ARRIVING word's flavor: a slot InferScans retypes to a cell re-boxes it
            // by an entry store, which takes this count over.
            // An array copied on entry is already the frame's own count, which the box takes over.
            $flavor = \Compile\Mir\VecCopyOnAssign::paramCopiedOnEntry($fn, $p, false) ? '' : $this->boxValueFlavor($p->type);
            if ($flavor !== '') { $out .= $this->rcRetainReg($v, $flavor); }
            return $out . $this->newOwnedBoxIr($name, $v);
        }
        return '';
    }

    /** @param array<string, bool> $paramNames */
    private function emitRefCellBoxes(Node $body, array $paramNames, ?FunctionDef $fn = null): string
    {
        $this->locals->collectRefCellSet($body);
        $out = '';
        foreach ($this->locals->refCellTargets as $rname => $_) {
            if (isset($this->locals->refLocals[$rname]) && isset($paramNames[$rname])) {
                // A by-ref CELL param whose reference is stored: one frame box every `&$v` shares
                // (a raw `array &$a` keeps the copy path in emitRefCell).
                if (($this->locals->refParamTypes[$rname] ?? null) !== null
                    && $this->locals->refParamTypes[$rname]->kind === Type::KIND_CELL
                    && !isset($this->locals->ownedBoxes[$rname]) && !$this->frame->returnsByRef
                    && !isset($this->locals->captureRefs[$rname]) && !isset($this->locals->aliasLocals[$rname])) {
                    $out .= $this->boxCapturedByRefParamIr($rname);
                }
                continue;
            }
            if (isset($paramNames[$rname])) {
                $out .= $this->boxRefCellParamIr($rname, $fn);
                continue;
            }
            if (!isset($this->locals->slots[$rname])) { continue; }
            if (isset($this->locals->refLocals[$rname])) { continue; }
            // NULL, not the slot's current word. The prologue runs before the
            // program's first store, so that word is whatever the frame held —
            // and the box is a CELL channel now ({@see \Compile\Mir\Passes\
            // InferNodes::collectRefCellLocals} retypes the slot), so it has to
            // start self-describing. php agrees: a variable that exists only
            // because a reference was taken to it reads null.
            $out .= $this->newOwnedBoxIr($rname, (string)\Compile\MemoryAbi::CELL_NULL);
            // What the slot READS is what a store through it must WRITE. This is
            // the same fact `&C::$s` needed ({@see EmitLlvmObjects::emitRefAddr})
            // and the same field that carries it: the forward-cellify plant in
            // {@see EmitLlvmLocals::emitStoreLocal} keys off refParamTypes, so
            // saying CELL here is what makes `$a = 1` NaN-box before it goes
            // through the address instead of landing as a raw word.
            $this->locals->refParamTypes[$rname] = \Compile\Mir\Type::cell();
        }
        return $out;
    }

    /** The @__prof array + bump + atexit dump (preamble, profile mode only). */
    /**
     * The `atexit` trampoline for register_shutdown_function's queue.
     *
     * atexit takes a nullary C function, and the drain itself is PHP
     * (`__mc_run_shutdown` in prelude/errors.php) because it invokes user
     * callables. So the trampoline is the one-line bridge between the two —
     * the same shape `@__manticore_profile_dump` uses.
     */
    private function shutdownRuntime(): string
    {
        if (!$this->needsErrorHandlers) { return ''; }
        $out  = "define void @__manticore_shutdown() {\nentry:\n";
        $out .= "  %r = call i64 @manticore___mc_run_shutdown()\n";
        $out .= $this->atexitUncaughtTail();
        return $out;
    }

    /**
     * atexit trampoline for the ob drain — same one-line bridge as
     * {@see shutdownRuntime}, and PHP for the same reason: `ob_end_flush()`
     * invokes user handlers.
     */
    private function obShutdownRuntime(): string
    {
        if (!$this->needsOb) { return ''; }
        $out  = "define void @__manticore_ob_shutdown() {\nentry:\n";
        $out .= "  %r = call i64 @manticore___mc_ob_shutdown()\n";
        $out .= $this->atexitUncaughtTail();
        return $out;
    }

    /**
     * The end of an atexit trampoline: an exception the PHP drain left in the
     * slot goes to the uncaught path (handler, else the fatal), as php reports
     * one thrown at shutdown. libc would otherwise carry on with it pending.
     * EhLowerIr leaves the trampolines unlowered.
     */
    private function atexitUncaughtTail(): string
    {
        if (!$this->rt->needsExceptions) { return "  ret void\n}\n"; }
        return "  %x = load ptr, ptr @__mc_exc\n"
            . "  %xs = icmp ne ptr %x, null\n"
            . "  br i1 %xs, label %unc, label %ok\n"
            . "unc:\n"
            . "  store ptr null, ptr @__mc_exc\n"
            . "  call void @__mc_uncaught(ptr %x)\n"
            . "  unreachable\n"
            . "ok:\n"
            . "  ret void\n}\n";
    }

    private function profileRuntime(): string
    {
        if (!\Compile\Debug::$profile && !\Compile\Debug::$allocTrace) { return ''; }
        // atexit/dprintf are declared once via libcExtra (see the preamble) so
        // they don't collide with the uncaught handler's dprintf.
        // 0-6: per-flavor alloc/retain/release. 7-13: retain by SOURCE category
        // (which call-site emitted it) so the over-retain can be targeted.
        // 14-15: array-alloc traffic — total (all __mir_alloc_array_tagged, incl.
        // cow clones / unshift reallocs) and the empty-`[]` share (cap==0), the
        // ceiling for the immortal-empty-array singleton.
        // 16-23: small-object POOL traffic. `pool_alloc` is every request the
        // pool sees; of those `pool_hit` popped a freelist, `pool_miss` carved a
        // fresh block out of a span, and `pool_bypass` was too big and went to
        // libc. `pool_free` counts blocks pushed back. The last two attribute
        // the CALLER — object/vec headers and hash bucket side-arrays — so a
        // change can be shown to have removed allocations of a named kind and
        // not merely moved them. Counts are deterministic; rps is not.
        // (Array buffers need no counter of their own: `arr_alloc_total` at 14
        // already is one.)
        $names = ['str_alloc', 'str_retain', 'str_release', 'rc_retain',
                  'rc_release', 'assoc_retain', 'assoc_release',
                  'retain_alias', 'retain_capture', 'retain_element',
                  'retain_assoc', 'retain_prop',                   'retain_static', 'retain_return',
                  'arr_alloc_total', 'arr_alloc_empty',
                  'pool_alloc', 'pool_hit', 'pool_miss', 'pool_free',
                  'pool_bypass', 'obj_alloc', 'bucket_alloc',
                  'str_reclaim', 'tagged_alloc', 'tagged_reclaim',
                  'array_reclaim', 'str_arena_alloc', 'array_arena_alloc',
                  'bucket_reclaim', 'cc_reclaim', 'array_retain_call',
                  'array_release_call', 'array_retain_rc', 'array_release_rc',
                  'array_release_repr', 'array_release_buf', 'array_release_obj',
                  'array_release_str', 'array_release_cell',
                  'array_release_own_obj', 'array_release_own_str',
                  'array_release_own_cell', 'array_retain_repr',
                  'array_retain_buf', 'array_retain_obj', 'array_retain_str',
                  'array_retain_cell',
                  // 48-53: the SELF-ROUTING helpers cross families in silence.
                  // __mir_rc_retain/_release dispatch on the tag at ptr-8 and
                  // their STRING arms bump nothing; __mir_rc_retain_str/_release_str
                  // do the mirror image for objects. So rc_retain - rc_release is
                  // obj-only increments minus obj-only decrements, MISSING every
                  // object ref that arrived through a string helper. Until these
                  // exist no imbalance equation over the two is valid.
                  'rc_retain_misroute', 'rc_release_misroute',
                  'str_retain_viaobj', 'str_release_viaobj',
                  // 52-55: element/cell WALK traffic. An array release walks its
                  // elements and calls the same __mir_rc_* helpers an emitted
                  // retain site calls, so rc_retain/rc_release today mix "a site
                  // ran" with "a walk touched one element". Subtract these to get
                  // site-level traffic.
                  'rc_retain_elemwalk', 'rc_release_elemwalk',
                  'rc_retain_cellwalk', 'rc_release_cellwalk',
                  // 56: a release that landed on an IMMORTAL buffer (rc < 0).
                  // arr_alloc_total + array_retain_rc - array_release_rc reads
                  // -314M against 23.6M live arrays on the g139 Doctrine dump;
                  // this counter decides whether that is the immortal singleton
                  // being decremented in a loop or a real uncounted retain.
                  'array_release_immortal',
                  // 57-61: BYTES, not counts. Counts cannot say which family
                  // holds the gigabytes: 9.7M objects, 59.6M strings and 23.6M
                  // arrays are three numbers with no common unit. These give one.
                  'bytes_alloc_obj', 'bytes_alloc_str', 'bytes_alloc_arr',
                  'bytes_free_str', 'bytes_free_arr',
                  // 62-65: why a possible cycle root was NOT buffered. The
                  // number of tokens a build ever frees is ~375 000 no matter
                  // whether 0.8M or 2.75M are allocated, which reads as the
                  // collector SATURATING rather than as one leaking site. These
                  // four say which arm of `cc_add_root` swallows the rest.
                  'cc_root_busy', 'cc_root_purple', 'cc_root_buffered',
                  'cc_root_push'];
        // ONE spelling of the array length: the global, the bump GEP and the
        // dump loop all read it from the name list. They disagreed before — the
        // global was [16 x i64] while the dump indexed it as [14 x i64].
        $slots = (string)\count($names);
        $out  = "@__prof = linkonce_odr global [" . $slots . " x i64] zeroinitializer\n";
        if (\Compile\Debug::$allocTrace) {
            $out .= "@__prof.tick = linkonce_odr global i64 0\n";
        }
        $i = 0;
        foreach ($names as $nm) {
            // Each escape (`\0A` newline, `\00` NUL) is one byte in the
            // array; the rest map 1:1 from the PHP literal, so the declared
            // length is just the printable-text length plus those two bytes.
            $text = '[PROFILE] ' . $nm . '=%lld';
            $byteLen = \strlen($text) + 2;
            $out .= '@__prof.fmt.' . (string)$i . ' = private unnamed_addr constant ['
                  . (string)$byteLen . ' x i8] c"' . $text . '\0A\00"' . "\n";
            $i = $i + 1;
        }
        $out .= "define void @__prof_bump(i64 %i) {\nentry:\n";
        $out .= "  %p = getelementptr inbounds [" . $slots . " x i64], ptr @__prof, i64 0, i64 %i\n";
        $out .= "  %v = load i64, ptr %p\n";
        $out .= "  %v1 = add i64 %v, 1\n";
        $out .= "  store i64 %v1, ptr %p\n";
        if (\Compile\Debug::$allocTrace) {
            // A capped compiler can be killed before atexit. Emit one aggregate
            // snapshot every 2^24 counter events: enough resolution to catch a
            // phase transition, but no per-allocation trace storm.
            $out .= "  %t = load i64, ptr @__prof.tick\n";
            $out .= "  %t1 = add i64 %t, 1\n";
            $out .= "  store i64 %t1, ptr @__prof.tick\n";
            $out .= "  %tm = and i64 %t1, 16777215\n";
            $out .= "  %cp = icmp eq i64 %tm, 0\n";
            $out .= "  br i1 %cp, label %checkpoint, label %done\n";
            $out .= "checkpoint:\n";
            $out .= "  call void @__manticore_profile_dump()\n";
            $out .= "  br label %done\n";
            $out .= "done:\n";
        }
        $out .= "  ret void\n}\n";
        // Counts cannot express bytes, and reusing @__prof_bump would need one
        // call per byte. Same array, same GEP, add N instead of 1. Deliberately
        // NOT tick-aware: a byte counter must never drive a checkpoint dump,
        // or the dump interval would depend on allocation SIZE.
        $out .= "define void @__prof_add(i64 %i, i64 %n) {\nentry:\n";
        $out .= "  %p = getelementptr inbounds [" . $slots . " x i64], ptr @__prof, i64 0, i64 %i\n";
        $out .= "  %v = load i64, ptr %p\n";
        $out .= "  %v1 = add i64 %v, %n\n";
        $out .= "  store i64 %v1, ptr %p\n";
        $out .= "  ret void\n}\n";
        $out .= "define void @__manticore_profile_dump() {\nentry:\n";
        // Ordered after the program's own output, not spliced into it.
        if ($this->rt->needsOutBuf) { $out .= "  call void @__mir_out_flush()\n"; }
        $n = \count($names);
        for ($j = 0; $j < $n; $j = $j + 1) {
            $out .= '  %p' . (string)$j . ' = getelementptr inbounds [' . $slots . ' x i64], ptr @__prof, i64 0, i64 '
                  . (string)$j . "\n";
            $out .= '  %v' . (string)$j . ' = load i64, ptr %p' . (string)$j . "\n";
            $out .= '  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @__prof.fmt.'
                  . (string)$j . ', i64 %v' . (string)$j . ")\n";
        }
        $out .= $this->classCensusDump();
        $out .= "  ret void\n}\n";
        return $out . $this->classCensusRuntime();
    }

    /**
     * Per-CLASS alloc/free census — `[CLASS] id=<n> alloc=<a> free=<f>` at exit
     * for every class that allocated at least once. The id→name map is printed
     * at COMPILE time (see EmitLlvm::classCensusMap), not carried in the binary.
     *
     * ⚠ It must be a LOOP over an array, never code per class. The first cut
     * unrolled a branch, a format global and a dprintf for each of ~2800 classes;
     * clang answered `cannot encode offset of relocations; object file too large`
     * on a six-line program. Diagnostic code has to stay O(1) in the class count.
     *
     * ⚠ The table is sized from THIS module while `@__prof_class` is linkonce_odr
     * like every other runtime helper, so a program linking a prebuilt stdlib
     * keeps ONE body and one size. The bound check is load-bearing: an id from
     * the other module must be dropped, never written past the end — the exact
     * trap the 30-slot @__prof array fell into when a 31st counter was added.
     */
    /** One bounds-checked `tab[id]++` body. Two tables, one shape — so the alloc
     *  and free halves cannot drift apart. The bound check is load-bearing: an id
     *  from another module must be dropped, never written past the end. */
    private function classCensusBump(string $fn, string $tab, int $n): string
    {
        $out  = 'define void @' . $fn . "(i64 %id) {\nentry:\n";
        $out .= "  %lo = icmp slt i64 %id, 0\n";
        $out .= '  %hi = icmp sge i64 %id, ' . (string)$n . "\n";
        $out .= "  %bad = or i1 %lo, %hi\n";
        $out .= "  br i1 %bad, label %done, label %ok\n";
        $out .= "ok:\n";
        $out .= '  %p = getelementptr inbounds [' . (string)$n
              . ' x i64], ptr @' . $tab . ", i64 0, i64 %id\n";
        $out .= "  %v = load i64, ptr %p\n";
        $out .= "  %v1 = add i64 %v, 1\n";
        $out .= "  store i64 %v1, ptr %p\n";
        $out .= "  br label %done\n";
        $out .= "done:\n  ret void\n}\n";
        return $out;
    }

    private function classCensusRuntime(): string
    {
        $n = $this->classCensusSize();
        $out  = '@__prof_class_tab = linkonce_odr global [' . (string)$n
              . " x i64] zeroinitializer\n";
        // The FREE half. An allocation census answers "what does this program
        // churn"; only alloc MINUS free answers "what is still alive at the
        // peak", which is the question that decides whether a peak is the cost
        // of holding the program or the cost of not letting go of it.
        $out .= '@__prof_class_free_tab = linkonce_odr global [' . (string)$n
              . " x i64] zeroinitializer\n";
        $txt = '[CLASS] idx=%lld alloc=%lld free=%lld';
        $out .= '@__prof.clsfmt = private unnamed_addr constant ['
              . (string)(\strlen($txt) + 2) . ' x i8] c"' . $txt . '\\0A\\00"' . "\n";
        $out .= $this->classCensusBump('__prof_class', '__prof_class_tab', $n);
        $out .= $this->classCensusBump('__prof_class_free', '__prof_class_free_tab', $n);
        // The id→name map is a COMPILE-time artifact, not a runtime one: carrying
        // 2800 name strings and their relocations is what blew the object file up.
        // One line per class on stderr, which the harness captures beside the
        // build log; `[CLASS] id=N` from the run then reads back through it.
        foreach ($this->classCensusIndex() as $nm => $ix) {
            \error_log('[CLASSMAP] ' . (string)$ix . ' ' . $nm);
        }
        return $out;
    }

    /** One spelling of the census table length — the global, the bound check
     *  and the dump loop must not disagree. */
    private function classCensusSize(): int
    {
        return \count($this->classCensusIndex());
    }

    /**
     * class name → DENSE index. `ClassDef::$classId` is `stableClassId()`, a
     * HASH — ids run to ~1e15 and an array indexed by one is not a table, it is
     * a 7-petabyte allocation. The census needs its own contiguous numbering.
     *
     * @return array<string,int>
     */
    private function classCensusIndex(): array
    {
        if (\count($this->classes) === $this->censusIdxClasses) { return $this->censusIdxMemo; }
        $m = [];
        $i = 0;
        foreach ($this->classes as $cd) {
            if ($cd->isStruct) { continue; }
            $m[$cd->name] = $i;
            $i = $i + 1;
        }
        $this->censusIdxMemo = $m;
        $this->censusIdxClasses = \count($this->classes);
        return $m;
    }

    /** @var array<string,int> */
    private array $censusIdxMemo = [];
    private int $censusIdxClasses = -1;

    /** The dump half: ONE loop, silent for a class that never allocated. */
    private function classCensusDump(): string
    {
        $n = (string)$this->classCensusSize();
        $o  = "  br label %clsloop\nclsloop:\n";
        $o .= "  %ci = phi i64 [0, %entry], [%ci2, %clsnext]\n";
        $o .= '  %cdone = icmp sge i64 %ci, ' . $n . "\n";
        $o .= "  br i1 %cdone, label %clsend, label %clsbody\n";
        $o .= "clsbody:\n";
        $o .= '  %cap = getelementptr inbounds [' . $n
            . " x i64], ptr @__prof_class_tab, i64 0, i64 %ci\n";
        $o .= "  %cav = load i64, ptr %cap\n";
        $o .= "  %cnz = icmp ne i64 %cav, 0\n";
        $o .= "  br i1 %cnz, label %clsprint, label %clsnext\n";
        $o .= "clsprint:\n";
        $o .= '  %cfp = getelementptr inbounds [' . $n
            . " x i64], ptr @__prof_class_free_tab, i64 0, i64 %ci\n";
        $o .= "  %cfv = load i64, ptr %cfp\n";
        $o .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @__prof.clsfmt,"
            . " i64 %ci, i64 %cav, i64 %cfv)\n";
        $o .= "  br label %clsnext\n";
        $o .= "clsnext:\n";
        $o .= "  %ci2 = add i64 %ci, 1\n";
        $o .= "  br label %clsloop\n";
        $o .= "clsend:\n";
        return $o;
    }

    /**
     * `@__mir_uncaught()` — the top-level fatal an uncaught throw ends in
     * (`@__mc_uncaught` calls it through `@__mc_uncaught_fn`, which @main sets).
     * Renders PHP's `PHP Fatal error:  Uncaught <Class>: <message>` to stderr
     * and exits 255. Class name comes from a runtime class_id switch; the
     * message is the Throwable's first property (`message`, same offset for
     * every Throwable).
     */
    private function emitUncaughtHandler(): string
    {
        $this->libcExtra['exit'] = 'declare void @exit(i32)';
        $this->libcExtra['dprintf'] = 'declare i32 @dprintf(i32, ptr, ...)';
        // message offset: the Exception layout is shared by every Throwable.
        $exc = $this->classes['Exception'] ?? null;
        $msgOff = $exc !== null ? $exc->propertyOffset('message') : 16;
        $strs = '';
        $cases = '';
        $bodies = '';
        // Only a Throwable can be the value in `@__mir_thrown`, so only a
        // Throwable's name can ever be printed here. The switch used to name
        // EVERY non-struct class in the module — a name string global, a case
        // entry and a three-line block each, for classes that cannot reach this
        // handler. In a module with 196 classes that is ~800 lines and 196
        // globals to print at most one of.
        foreach ($this->classes as $cls) {
            if ($cls->isStruct) { continue; }
            if (!$this->classImplementsIface($cls->name, 'Throwable')) { continue; }
            $id = (string)$cls->classId;
            $sym = '@__mir_ucn_' . $id;
            $strs .= $this->strGlobalDef($sym, $cls->name);
            $cases .= '    i64 ' . $id . ', label %uc_' . $id . "\n";
            $bodies .= 'uc_' . $id . ":\n"
                . '  store ptr ' . $this->strSymBytes($sym) . ", ptr %cn\n"
                . "  br label %named\n";
        }
        $strs .= $this->strGlobalDef('@__mir_ucn_def', 'Exception');
        $empty = $this->strSymBytes('@.cstr.empty');
        $out = $strs;
        $out .= "define void @__mir_uncaught() {\nentry:\n";
        $out .= "  %cn = alloca ptr\n";
        $out .= '  store ptr ' . $this->strSymBytes('@__mir_ucn_def') . ", ptr %cn\n";
        $out .= "  %e = load ptr, ptr @__mir_thrown\n";
        // A set_exception_handler() gets the Throwable first, exactly as php
        // does — and when one ran, php prints NOTHING of its own AND EXITS 0
        // (verified against the oracle: 255 is the status of an exception that
        // reached nobody). So the handler's return short-circuits the "PHP Fatal
        // error: Uncaught …" line below. Shutdown functions still run — the exit
        // is libc's, so the atexit hook fires on this path too.
        if ($this->needsErrorHandlers) {
            $out .= "  %eb = call i64 @__manticore_box_object(ptr %e)\n";
            $out .= "  %handled = call i64 @manticore___mc_dispatch_uncaught(i64 %eb)\n";
            // A handler that throws: its exception is the uncaught one now (php
            // prints its fatal). The handler stack is already empty, so the
            // re-entry prints. EhLowerIr leaves this function unlowered.
            $out .= "  %hx = load ptr, ptr @__mc_exc\n";
            $out .= "  %hxs = icmp ne ptr %hx, null\n";
            $out .= "  br i1 %hxs, label %uc_rethrown, label %uc_ret\n";
            $out .= "uc_rethrown:\n";
            $out .= "  store ptr null, ptr @__mc_exc\n";
            $out .= "  store ptr %hx, ptr @__mir_thrown\n";
            $out .= "  call void @__mir_uncaught()\n";
            $out .= "  unreachable\n";
            $out .= "uc_ret:\n";
            $out .= "  %washandled = icmp ne i64 %handled, 0\n";
            $out .= "  br i1 %washandled, label %uc_handled, label %uc_print\n";
            $out .= "uc_handled:\n";
            $out .= "  call void @exit(i32 0)\n";
            $out .= "  unreachable\n";
            $out .= "uc_print:\n";
            $this->rt->needsTagged = true;
        }
        $out .= "  %z = icmp eq ptr %e, null\n";
        $out .= "  br i1 %z, label %named, label %have\n";
        $out .= "have:\n";
        $out .= "  %descI = load i64, ptr %e\n";
        $out .= "  %descp = inttoptr i64 %descI to ptr\n";
        $out .= "  %cid = load i64, ptr %descp\n";
        $out .= "  switch i64 %cid, label %named [\n" . $cases . "  ]\n";
        $out .= $bodies;
        $out .= "named:\n";
        $out .= "  %cname = load ptr, ptr %cn\n";
        $out .= "  %haveE = icmp ne ptr %e, null\n";
        $out .= "  br i1 %haveE, label %msg, label %print\n";
        $out .= "msg:\n";
        $out .= '  %mp = getelementptr i8, ptr %e, i64 ' . (string)$msgOff . "\n";
        $out .= "  %msgv = load ptr, ptr %mp\n";
        $out .= "  %mnz = icmp ne ptr %msgv, null\n";
        $out .= '  %msgf = select i1 %mnz, ptr %msgv, ptr ' . $empty . "\n";
        $out .= "  br label %print\n";
        $out .= "print:\n";
        $out .= '  %m = phi ptr [ ' . $empty . ', %named ], [ %msgf, %msg ]' . "\n";
        // Drain stdout before the fd-2 fatal line, so what the program printed
        // before throwing still comes first. Only when the module has a funnel:
        // a program with no output has nothing to drain, and referencing the
        // helper would be an undefined symbol link_stubs.sh quietly resolves
        // to `return 0`.
        if ($this->rt->needsOutBuf) { $out .= "  call void @__mir_out_flush()\n"; }
        $out .= "  call i32 (i32, ptr, ...) @dprintf(i32 2, ptr @.fmt.uncaught, ptr %cname, ptr %m)\n";
        $out .= "  call void @exit(i32 255)\n";
        $out .= "  unreachable\n}\n";
        return $out;
    }

    private function emitMain(FunctionDef $fn): string
    {
        $this->rt->needsCliArgv = true;
        $this->frame->isMain = true;
        $this->ehTmpBeginMain($fn);
        $header = "define i32 @main(i32 %argc, ptr %argv)"
            . " {\nentry:\n";
        if ($this->rt->needsExceptions) {
            // A throw no catch pad takes ends in the uncaught fatal: `@__mc_uncaught`
            // calls it through this hook, which the stdlib.o copy shares.
            $header .= "  store ptr @__mir_uncaught, ptr @__mc_uncaught_fn\n";
        }
        if (\Compile\Debug::$profile || \Compile\Debug::$allocTrace) {
            $header .= "  call i32 @atexit(ptr @__manticore_profile_dump)\n";
        }
        // register_shutdown_function's queue runs from an atexit hook, which is
        // what makes php's rule ("on a normal return, on exit(), and after an
        // uncaught exception") true by construction here: `ret i32 0` runs
        // atexit handlers, biExit calls libc exit(), and the uncaught path ends
        // in exit(255). One registration covers all three.
        // BEFORE the shutdown queue's registration, so it runs AFTER it: atexit
        // is LIFO, and php drains open output buffers last — a
        // register_shutdown_function() that echoes still lands in the buffer
        // that was open when it ran. Both run before libc flushes stdio, so the
        // drained bytes reach stdout on every exit path the queue covers.
        if ($this->needsOb) {
            $this->libcExtra['atexit'] = 'declare i32 @atexit(ptr)';
            $header .= "  call i32 @atexit(ptr @__manticore_ob_shutdown)\n";
        }
        if ($this->hasObjToStr) {
            $header .= "  store ptr @manticore___mir_obj_to_str, ptr @__mir_obj_to_str_hook\n";
            $header .= "  store ptr @manticore___mir_obj_to_str_soft, ptr @__mir_obj_to_str_soft_hook\n";
        }
        // Destructors still owed run AFTER the shutdown queue (registered next, so
        // atexit's LIFO runs it first) and BEFORE the ob drain: php's order.
        $this->libcExtra['atexit'] = 'declare i32 @atexit(ptr)';
        $header .= "  call i32 @atexit(ptr @__manticore_dtor_shutdown)\n";
        if ($this->needsErrorHandlers) {
            $this->libcExtra['atexit'] = 'declare i32 @atexit(ptr)';
            $header .= "  call i32 @atexit(ptr @__manticore_shutdown)\n";
        }
        // php's CLI ignores SIGPIPE before it runs a line of the script
        // (sapi/cli/php_cli.c: `signal(SIGPIPE, SIG_IGN)`), so a peer that
        // closes mid-write is an EPIPE the stream layer reports, never death
        // with the stdout buffer unflushed. The spelling must match the
        // `Runtime\Libc\sys_signal` binding: one C symbol, one declare.
        // SIGPIPE is 13 and SIG_IGN is 1 on Darwin and Linux alike.
        $this->libcExtra['signal'] = 'declare i64 @signal(i32, ptr)';
        $header .= "  call i64 @signal(i32 13, ptr inttoptr (i64 1 to ptr))\n";
        // Capture argc/argv into module globals so the FFI-bound
        // manticore_cli_argc/argv (Main.php #[Symbol]) can read them.
        $ac = $this->ssa->allocReg();
        $header .= '  ' . $ac . ' = sext i32 %argc to i64' . "\n";
        $header .= '  store i64 ' . $ac . ", ptr @__manticore_argc\n";
        $header .= "  store ptr %argv, ptr @__manticore_argv\n";
        if (\Compile\Debug::$ccTrace) {
            // Arm the baked collector trace only when the RUNTIME env says so
            // ({@see EmitLlvmRuntime::ccTraceGlobals}).
            $this->libcExtra['getenv'] = 'declare ptr @getenv(ptr)';
            $te = $this->ssa->allocReg();
            $header .= '  ' . $te . " = call ptr @getenv(ptr @.cct.env)\n";
            $tn = $this->ssa->allocReg();
            $header .= '  ' . $tn . ' = icmp ne ptr ' . $te . ", null\n";
            $tf = $this->ssa->allocReg();
            $header .= '  ' . $tf . ' = select i1 ' . $tn . ", ptr @dprintf, ptr @__mir_cc_trace_noop\n";
            $header .= '  store ptr ' . $tf . ", ptr @__mir_cc_trace_fn\n";
        }
        $body = $this->preallocateLocals($fn->body);
        $body .= $this->initOwnSlots($fn->body);
        // Top-level code takes references too — `$refs = [&$a];` at file scope
        // is the shape the corpus actually hits first. See the note at the
        // matching line in the ordinary function emitter.
        $this->locals->ownedBoxes = [];
        $body .= $this->emitRefCellBoxes($fn->body, []);
        $body .= $this->emitElemRefBoxSlots($fn->body);
        // …and `use (&$x)` at file scope: the same heap box the function
        // prologue plants, so a store here releases what it overwrites.
        $this->locals->byRefCaptured = [];
        $this->locals->collectByRefCaptured($fn->body);
        $this->noteBoundRefLocals($fn->body);
        foreach ($this->locals->byRefCaptured as $bname => $_) {
            if (!isset($this->locals->slots[$bname])) { continue; }
            if (isset($this->locals->refLocals[$bname])) { continue; }
            if (isset($this->locals->globalBacked[$bname])) { continue; }
            $body .= $this->newOwnedBoxIr($bname, $this->emptyBoxWord($bname));
        }
        // A global cell whose default is not a link-time constant (an array
        // literal on a static property) is built HERE, before any top-level
        // statement, so the first read/append sees a real array and not 0.
        $body .= $this->emitGlobalRuntimeInits();
        $body .= $this->emitNode($fn->body);
        // The destructor sweep runs from atexit, after main's frame is gone, so a
        // destructor that throws needs a landing pad of its own. Uncaught there,
        // php prints the fatal and runs no further destructor.
        $dsh = "define void @__manticore_dtor_shutdown()"
            . " {\nentry:\n";
        // Once: exit() inside a destructor re-enters libc's exit, which runs this
        // hook again — that nested run must not resume the sweep (php stops).
        $dsh .= "  %dn = load i64, ptr @__mir_dtor_done\n";
        $dsh .= "  %dd = icmp ne i64 %dn, 0\n";
        $dsh .= "  br i1 %dd, label %out, label %first\n";
        $dsh .= "out:\n  ret void\n";
        $dsh .= "first:\n";
        $dsh .= "  store i64 1, ptr @__mir_dtor_done\n";
        if ($this->rt->needsExceptions) {
            $dsh .= "  br label %arm\n";
            $dsh .= "arm:\n";
            $dsh .= "  invoke void @__mir_dtor_sweep() to label %swept unwind label %lp\n";
            $dsh .= "swept:\n";
            $dsh .= "  ret void\n";
            $dsh .= \Compile\Runtime\ExceptionRuntime::catchPad('lp', '%l', '%lx', '%lo');
            $dsh .= "  br label %unc\n";
            $dsh .= "unc:\n";
            if ($this->needsErrorHandlers) {
                // A set_exception_handler() takes the Throwable and the sweep
                // carries on with the next destructor, as php does.
                $dsh .= "  %e = load ptr, ptr @__mir_thrown\n";
                $dsh .= "  %eb = call i64 @__manticore_box_object(ptr %e)\n";
                // A handler that throws itself is fatal, not a second dispatch.
                $dsh .= "  %inh = load i64, ptr @__mir_dtor_inh\n";
                $dsh .= "  %inhn = icmp ne i64 %inh, 0\n";
                $dsh .= "  br i1 %inhn, label %fatal, label %disp\n";
                $dsh .= "disp:\n";
                $dsh .= "  store i64 1, ptr @__mir_dtor_inh\n";
                $dsh .= "  %handled = invoke i64 @manticore___mc_dispatch_uncaught_keep(i64 %eb) to label %dispok unwind label %lp\n";
                $dsh .= "dispok:\n";
                $dsh .= "  store i64 0, ptr @__mir_dtor_inh\n";
                $dsh .= "  %washandled = icmp ne i64 %handled, 0\n";
                $dsh .= "  br i1 %washandled, label %arm, label %fatal\n";
                $dsh .= "fatal:\n";
            }
            $dsh .= "  call void @__mir_uncaught()\n";
            $dsh .= "  unreachable\n}\n\n";
        } else {
            $dsh .= "  call void @__mir_dtor_sweep()\n";
            $dsh .= "  ret void\n}\n\n";
        }
        $body .= "  ret i32 0\n" . $this->ehTmpEnd();
        return $header . $body . "}\n\n" . $dsh;
    }

    /**
     * Materialise every global cell whose default {@see globalInit} could not
     * render as a link-time constant. Only a static property can carry one
     * (every other `addGlobalCell` caller registers `IntConst(0)`), so this is
     * the `public static array $xs = [...]` initialiser and nothing else.
     */
    private function emitGlobalRuntimeInits(): string
    {
        $out = '';
        $gi = 0;
        foreach ($this->globalNames as $gname) {
            $def = $this->globalDefaults[$gi];
            $gi = $gi + 1;
            if ($this->globalInitIsConst($def)) { continue; }
            $out .= $this->emitNode($def);
            $out .= $this->coerceToI64();
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $gname . "\n";
        }
        return $out;
    }

    /**
     * The {@see OwnershipFlow} return path: the drop of every local the flow
     * owns here ({@see Return_::$ownDrops}) but the one the return MOVES —
     * `$moved`, the owned local that is the whole returned value, unless the
     * return rebuilt it into a fresh cell array (then the source is dropped).
     * An `$arms` name is dropped only when the returned word `$val` is not the
     * one its slot holds ({@see retLeave}).
     *
     * @param array<string,bool> $arms
     */
    private function ownReturnIr(Return_ $r, string $moved, array $arms, string $val): string
    {
        $out = '';
        $vm = '';
        $taken = '';
        foreach ($r->ownDrops as $d) {
            $t = $d->target;
            if ($t === null || $t->kind !== Node::KIND_LOAD_LOCAL) { continue; }
            $name = $this->asLoadLocalNode($t)->name;
            if ($name === $moved || $this->isForeachTempDrop($d)) { continue; }
            $slot = $this->ownOpSlot($d);
            if ($slot === '') { continue; }
            if (!isset($arms[$name]) || $val === '') {
                $out .= $this->ownDropIr($slot, $d);
                continue;
            }
            // The arm that ran IS the returned word (payload bits: the value may
            // have been boxed since): that one moves, once; every other drops.
            if ($vm === '') {
                $vm = $this->ssa->allocReg();
                $out .= '  ' . $vm . ' = and i64 ' . $val . ", 281474976710655\n";
            }
            $w = $this->ssa->allocReg();
            $wm = $this->ssa->allocReg();
            $eq = $this->ssa->allocReg();
            $out .= '  ' . $w . ' = load i64, ptr ' . $slot . "\n";
            $out .= '  ' . $wm . ' = and i64 ' . $w . ", 281474976710655\n";
            $out .= '  ' . $eq . ' = icmp eq i64 ' . $wm . ', ' . $vm . "\n";
            if ($taken !== '') {
                $fresh = $this->ssa->allocReg();
                $nt = $this->ssa->allocReg();
                $or = $this->ssa->allocReg();
                $out .= '  ' . $nt . ' = xor i1 ' . $taken . ", true\n";
                $out .= '  ' . $fresh . ' = and i1 ' . $eq . ', ' . $nt . "\n";
                $out .= '  ' . $or . ' = or i1 ' . $taken . ', ' . $eq . "\n";
                $eq = $fresh;
                $taken = $or;
            } else {
                $taken = $eq;
            }
            $dropL = $this->ssa->allocLabel('ret.armdrop');
            $keepL = $this->ssa->allocLabel('ret.armkeep');
            $out .= '  br i1 ' . $eq . ', label %' . $keepL . ', label %' . $dropL . "\n";
            $out .= $dropL . ":\n" . $this->ownDropIr($slot, $d) . '  br label %' . $keepL . "\n";
            $out .= $keepL . ":\n";
        }
        return $out;
    }

    /**
     * A return's leave sequence: {@see OwnershipFlow}'s drops ({@see
     * ownReturnIr}), then `$leave`. The pass decided every drop; the ones in
     * {@see Return_::$ownArms} wait for the returned word `$val`, compared here.
     */
    private function retLeave(Return_ $r, string $moved, string $val, string $leave): string
    {
        // Every open foreach gives back its iterator / temporary first: php
        // frees those inside the open trys, so their destructors are catchable.
        $temps = $this->gen->inGenerator ? '' : $this->releaseAggItersLeftBy(0);
        foreach ($r->ownDrops as $d) {
            if (!$this->isForeachTempDrop($d)) { continue; }
            $slot = $this->ownOpSlot($d);
            if ($slot !== '') { $temps .= $this->ownDropIr($slot, $d); }
        }
        $out = $this->ehLeaveMark($this->ownReturnIr($r, $moved, $r->ownArms, $val), 0) . $leave;
        // a destructor run by a local's drop throws out of the frame, past every open try
        if ($this->cf->inTry()) { $out = $this->ehTagInlined($out, 0); }
        return $this->ehLeaveMark($temps, 0) . $out;
    }

    /** Is `$d` the drop of the hidden local that holds a foreach's subject? */
    private function isForeachTempDrop(\Compile\Mir\MemoryOp_ $d): bool
    {
        $t = $d->target;
        return $t !== null && $t->kind === Node::KIND_LOAD_LOCAL
            && \str_starts_with($this->asLoadLocalNode($t)->name, LowerFromAst::FE_SUBJ_PREFIX);
    }


    /**
     * The i64 a value-less return yields. A closure/trampoline hands back a BOXED
     * null (its caller may be dynamic and read the word by tag), and so does an
     * untyped function whose erased result reads as a cell; everything else
     * keeps the historical raw 0, which its typed caller ignores.
     */
    private function implicitReturnValue(): string
    {
        return ($this->frame->isClosure || $this->frame->isTrampoline
            || $this->frame->returnType->kind === Type::KIND_UNKNOWN
            || $this->frame->returnType->kind === Type::KIND_CELL)
            ? (string)\Compile\MemoryAbi::CELL_NULL
            : '0';
    }

    /**
     * Local names the returned value MAY BE, so the return-path cleanup does not free
     * what it is handing back.
     *
     * Only a bare `return $x;` used to be recognised, so `return $cond ? 'lit' : $x;`
     * released $x AND returned it — a use-after-free that stayed invisible whenever the
     * caller read the value before anything else allocated. A closure return was enough
     * to expose it (`$fn = function (): string { $d = str_repeat('x', 5);
     * return $d === false ? 'F' : $d; }` handed back the bytes of an unrelated
     * allocation), and it is the canonical `string|false` idiom, so it is everywhere.
     *
     * Now only the conditionals OUTSIDE the ownership contract ({@see CondOwn} —
     * an erased arm) need the exemption; a covered one retained its arm, so the
     * local's release is correct and keeping the name here would leak. `match` is
     * listed too: it was missing entirely, so `return match($k) { 'a' => $s, … };`
     * freed $s on the way out.
     *
     * Conservative BY DESIGN: a name kept here leaks at worst, a name missed corrupts.
     * @return array<string,bool>
     */
    private function returnedLocalNames(?Node $v): array
    {
        if ($v === null) { return []; }
        if ($v->kind === Node::KIND_LOAD_LOCAL) {
            return [$this->asLoadLocalNode($v)->name => true];
        }
        // A conditional the ownership contract covers ({@see EmitLlvm::condOwnsResult})
        // retained its own arm, so the returned value no longer aliases the local's
        // reference — exempting it here would leak one instead.
        if (\Compile\Mir\CondOwn::isConditional($v)) {
            if ($this->condOwnsResult($v)) { return []; }
            $out = [];
            foreach (\Compile\Mir\CondOwn::arms($v) as $arm) {
                foreach ($this->returnedLocalNames($arm) as $k => $ignored) { $out[$k] = true; }
            }
            return $out;
        }
        return [];
    }

    /** Typed reads — a base-`Node` field access resolves by OFFSET under self-host. */
    private function asLoadLocalNode(\Compile\Mir\LoadLocal $n): \Compile\Mir\LoadLocal { return $n; }
    private function asStoreLocalNode(\Compile\Mir\StoreLocal $n): \Compile\Mir\StoreLocal { return $n; }


    /** The `ARRAY_ELEM_HINT_*` code a returned array must be conformed to, or
     *  null: the declared return names a concrete raw element and the value's
     *  own static element is a cell or erased. A CELL / UNKNOWN value is not
     *  conformed here: its unbox ({@see unboxCellToType}) already did, and a
     *  second conform is a second walk of the buffer. */
    private function returnConformKind(Type $vt): ?int
    {
        $rt = $this->frame->returnType;
        if ($rt === null || !($rt->isVec() || $rt->isAssoc()) || $rt->isShape() || $rt->element === null) { return null; }
        $code = $this->elementHintCodeForType($rt->element);
        if ($code === null || $code === \Compile\MemoryAbi::ARRAY_ELEM_HINT_CELL) { return null; }
        if (!($vt->isVec() || $vt->isAssoc())) { return null; }
        $ve = $vt->element;
        return ($ve === null || $ve->kind === Type::KIND_CELL || $ve->kind === Type::KIND_UNKNOWN) ? $code : null;
    }

    private function emitReturn(Return_ $n): string
    {
        $r = $n;
        $v = $r->value;
        // In __main (emitted as `i32 @main`): a top-level return ENDS THE SCRIPT,
        // valued or not, but is NOT its exit status — php CLI leaves `$?` at 0
        // for one (only exit()/die() and an uncaught throw set it). The value is
        // the INCLUDE-return the entry would hand its includer, and there is no
        // includer. symfony's own entry idiom is `return $app->run();` with
        // setAutoExit(false), which php exits 0 from — we reported the command's
        // status instead. So evaluate the expression (it IS the program: `run()`
        // does the work), discard it, and `ret i32 0`.
        //
        // The BARE form used to emit nothing and fall through, on the reasoning
        // that a polyfill bootstrap's `return require …` parses to `return null`
        // and must not end the program before the entry's own code runs. That
        // reasoning belongs to a NON-ENTRY file, and those never reach here:
        // {@see \Manticore\Main} rewrites every non-entry top-level return, at
        // any depth, into "store the value, jump past this file" before MIR
        // (tests/aot/cases/include_conditional_return/c_novalue.php is the bare
        // one). What was left was the asymmetry — `return 5;` ended the entry and
        // `return;` ran on — and it is silent.
        //
        // Ending here is not a bailout: `ret` from main runs the atexit chain, so
        // the output buffers still drain and the shutdown functions still run.
        if ($this->frame->isMain) {
            $out = '';
            if ($v !== null && $v->kind !== Node::KIND_NULL_CONST) {
                $out = $this->emitNode($v);
                $out .= $this->coerceToI64();
            }
            $out .= $this->emitPendingDiscard() . $this->emitFinallysLeaving($this->cf->finallyCount());
            return $out . "  ret i32 0\n" . $this->emitDeadLabel();
        }
        // Inside a generator, `return` FINISHES it (state = -1, resume → 0).
        // The return value (if any) is stashed in `retval` for getReturn().
        if ($this->gen->inGenerator) {
            $out = '';
            $rv = '';
            $moved = $r->ownMove && $v !== null && $v->kind === Node::KIND_LOAD_LOCAL
                ? $this->asLoadLocalNode($v)->name : '';
            // an `@unb.` word is released with the frame, so the return takes its own count
            if (isset($this->gen->unbound[$moved])) { $moved = ''; }
            if ($v !== null) {
                // `retval`@48 is the frame's own cell: an owned local moves in,
                // a fresh value's +1 does, a borrow is co-owned.
                $out .= $this->emitNode($v);
                $out .= $this->boxToCellShallow($v->type);
                $out .= $this->coerceToI64();
                $rb = $this->lastValue;
                $rv = $rb;
                if ($moved === '' && !$this->yieldValueFresh($v)) { $out .= $this->rcRetainReg($rb, 'cell'); }
                $orv = $this->ssa->allocReg();
                $out .= '  ' . $orv . ' = load i64, ptr ' . $this->gen->retvalPtr . "\n";
                $out .= '  store i64 ' . $rb . ', ptr ' . $this->gen->retvalPtr . "\n";
                $out .= $this->rcReleaseReg($orv, 'cell');
            }
            $out .= $this->emitPendingDiscard() . $this->emitFinallysLeaving($this->cf->finallyCount());
            $out .= $this->retLeave($r, $moved, $rv, '');
            $out .= $this->genFinishCurrent();
            $out .= '  store i64 -1, ptr ' . $this->gen->statePtr . "\n";
            return $out . "  ret i64 0\n" . $this->emitDeadLabel();
        }
        // OwnershipFlow's drops run after the value ({@see retLeave}), and
        // RELEASES FIRST, arena_leave AFTER — the order the fall-through cleanup
        // uses: after the bulk free an arena-confined local's header is freed
        // memory, and a release then handed libmalloc a pointer it never
        // allocated. `$returnedLocal` is the local that MOVES to the caller (the
        // flow owns it here); any other returned value is retained below.
        $returnedLocal = ($v !== null && $v->kind === Node::KIND_LOAD_LOCAL)
            ? $this->asLoadLocalNode($v)->name : null;
        if (!$r->ownMove) { $returnedLocal = null; }
        // A REBUILT return hands back a fresh cell array, not the local — so the
        // "ownership transfers to the caller" exemption does not apply and the
        // local must be dropped like any other. `function mk(): mixed { $v = [];
        // …; return $v; }` leaked the whole source vec plus one ref on every
        // element, with its release stranded in the unreachable dead block.
        // The +1 this return takes — ONE decision, the pass reads the same one
        // ({@see \Compile\Mir\Ownership::returnRetain}); the branches below execute it.
        // an unboxed int|float local is boxed fresh by the read: the caller takes that box, no retain (NumLocals)
        $retKind = $v === null
            || $v->kind === Node::KIND_LOAD_LOCAL && $this->isNumLocal($this->asLoadLocalNode($v)->name) ? \Compile\Mir\Ownership::RET_NONE
            : $this->own->returnRetain($v, $this->frame->returnType,
                $this->frame->isClosure || $this->frame->isTrampoline, $this->frame->erasedArrayReturn,
                $returnedLocal !== null && isset($this->frame->ownLocals[$returnedLocal]));
        $exempt = $this->returnRebuildsArray($v) ? [] : $this->returnedLocalNames($v);
        // A reference-box local hands the caller a count on its value at the
        // box release ({@see ownedBoxReleaseIr}); a return that retains the
        // value itself has already taken that count, and a second one leaks.
        if ($retKind !== \Compile\Mir\Ownership::RET_NONE) {
            foreach ($exempt as $en => $_) {
                if (isset($this->locals->ownedBoxes[$en])) { unset($exempt[$en]); }
            }
        }
        $ownMoved = ($returnedLocal !== null && !$this->returnRebuildsArray($v)) ? $returnedLocal : '';
        $leave = $this->emitOwnedBoxReleases($exempt);
        // Close the frame arena before every exit, so confined values
        // are freed on the path actually taken (the plan's trailing
        // arena_leave only covers fall-through). The return value is
        // escaping (RcHeap, heap-allocated), never arena, so freeing
        // the arena here can't touch it. The releases above must come FIRST:
        // after the arena bulk free an arena-confined local's header is freed
        // memory, and the release then handed libmalloc a pointer it never
        // allocated.
        $leave .= $this->frame->hasArena ? "  call void @__mir_arena_leave()\n" : '';
        if ($v === null) {
            return $this->finishReturn('', $this->implicitReturnValue(), $this->retLeave($r, $ownMoved, '', $leave));
        }
        // By-ref return: yield the *address* of the returned lvalue as i64.
        // `return $n` (a by-ref param forwards its held address, a plain local
        // returns its slot address) or `return $this->prop` (GEP to the field
        // slot). An unaddressable value falls through to the normal value path.
        if ($this->frame->returnsByRef) {
            $addrIr = $this->byRefLocalReturnBox($v, $ownMoved) ?? $this->byRefAddrOf($v);
            if ($addrIr !== null) {
                return $this->finishReturn($addrIr, $this->lastValue, $this->retLeave($r, $ownMoved, $this->lastValue, $leave));
            }
        }
        // An erased-array return normalizes every arm of a conditional it hands
        // back to +1 ({@see condOwnsResult}); the pass drops every owned local.
        if ($this->own->returnCondNormalized($v, $this->frame->erasedArrayReturn) && !$this->own->condOwnedTemp($v)) {
            $this->frame->erasedCond = $v;
        }
        $out = ($this->frame->returnType !== null && $this->frame->returnType->kind === Type::KIND_FLOAT)
            ? $this->emitNodeFloatSink($v) : $this->emitNode($v);
        $this->frame->erasedCond = null;
        // Uniform closure ABI: a closure returns a scalar as a tagged cell, so a
        // dynamic `callable` caller reads it by tag and a known caller unboxes to
        // the sig's concrete type ({@see emitInvoke}). Arrays/objects ride raw
        // (boxToCell would rebuild an array) — they fall through to the normal
        // return path below. Generators never reach here (the inGenerator branch
        // returns first).
        //
        // A CELL value under a declared OBJECT / ARRAY return is not one of
        // those scalars: the caller reads that return raw, so the tagged word
        // handed back as-is was released through its tag bits (SIGSEGV in
        // `(function ($s): P { return unserialize($s); })(…)`). It takes the
        // normal path below, which unboxes a cell to the declared type.
        $rawRet = $this->frame->returnType !== null && $v->type->kind === Type::KIND_CELL
            && ($this->frame->returnType->kind === Type::KIND_OBJ || $this->frame->returnType->isArray());
        if (($this->frame->isClosure || $this->frame->isTrampoline) && !$rawRet && \Compile\Mir\Ownership::cellBoxableKind($v->type)) {
            // The same +1 the `: mixed` path below takes: a BORROWED string
            // (`return $o->n;`) boxed as-is handed the caller a cell over a
            // buffer the object still owned, and the caller's release freed it
            // — the next `.=` on the property wrote into freed memory.
            if ($retKind === \Compile\Mir\Ownership::RET_CELL_PAYLOAD) {
                $out .= $this->retainCellPayload($v);
            } elseif ($retKind === \Compile\Mir\Ownership::RET_CELL_TAG) {
                // …and a borrowed CELL (`return $this->mixed;`), by tag.
                $this->rt->needsRc = true;
                $this->rt->needsStrRc = true;
                $out .= $this->coerceToI64();
                $out .= '  call void @__mir_cell_retain(i64 ' . $this->lastValue . ")\n";
            }
            $out .= $this->boxToCell($v->type, $v);
            return $this->finishReturn($out, $this->lastValue, $this->retLeave($r, $ownMoved, $this->lastValue, $leave));
        }
        // An UNKNOWN-typed closure return is a raw scalar from the compiler's
        // integer-arithmetic-on-cells path (`$x * 2` where $x is a plain cell
        // param → arithType yields unknown → a raw `mul i64`). The uniform ABI
        // requires a tagged cell, and under canonical NaN-boxing a raw int with
        // a 0 header is misread as a double — so box it by its runtime repr.
        // A passthrough `return $x` of a cell param is typed CELL (handled
        // above), never reaches here; arrays/objects travel raw (below).
        // An i64 carrier is probed rather than int-boxed: a bare-`array` param
        // is UNKNOWN too, and the uniform ABI handed it in already TAGGED —
        // `static fn ($o, array $v): array => $v` returned an int-boxed array
        // cell (php-cs-fixer's option normalizers). The probe still int-boxes a
        // raw int and leaves a tagged word alone.
        if (($this->frame->isClosure || $this->frame->isTrampoline) && $v->type->kind === Type::KIND_UNKNOWN) {
            $this->rt->needsTagged = true;
            if ($retKind === \Compile\Mir\Ownership::RET_ERASED) {
                // A borrowed erased array of an erased-array closure takes its +1
                // by tag before it is boxed.
                $sv = $this->lastValue;
                $st = $this->lastValueType;
                $out .= $this->coerceToI64();
                $out .= $this->rcRetainReg($this->lastValue, \Compile\Mir\Ownership::ERASED_ARR);
                $this->lastValue = $sv;
                $this->lastValueType = $st;
            }
            $out .= ($this->lastValueType === 'double' || $this->lastValueType === 'ptr')
                ? $this->boxLastByRepr() : $this->boxUnknownShallowIr();
            return $this->finishReturn($out, $this->lastValue, $this->retLeave($r, $ownMoved, $this->lastValue, $leave));
        }
        // The declared return is a CELL-element array but this arm still holds a
        // CONCRETE-element one: the arms disagreed (`return [false,'loc']` beside
        // `return ['body','']`), so {@see NarrowReturns::joinElem} typed the fn
        // `vec[cell]` and every arm must actually BE cell-element — otherwise the
        // reader unboxes this arm's raw string pointers by tag. Rebuild it with
        // each element boxed, left raw (an array slot travels raw).
        if (\Compile\Mir\Ownership::needsCellify($this->frame->returnType, $v->type)) {
            $out .= $this->emitCellifyArrayRaw($v->type->element, $this->cellifySourceFlavor($v));
            // The rebuild is a FRESH array (+1, owned by the caller — no retain,
            // unlike a borrowed passthrough), but it leaves a raw `ptr`: the ABI
            // returns a uniform i64, so it rides the carrier like every other
            // pointer return.
            $out .= $this->coerceToI64();
            return $this->finishReturn($out, $this->lastValue, $this->retLeave($r, $ownMoved, $this->lastValue, $leave));
        }
        // A `mixed` / union (cell) return boxes the value to a tagged
        // cell unless it already is one.
        if ($this->frame->returnType !== null
            && $this->frame->returnType->kind === Type::KIND_CELL
            && $v->type->kind !== Type::KIND_CELL) {
            // +1 the payload of a BORROWED value before it is boxed into the
            // returned cell — the caller (its array slot / local) co-owns it by
            // pointer, exactly like a store into a cell array ({@see
            // retainCellPayload}). Without this a `: mixed`/union fn returning a
            // string PARAM (`__mc_ini_value` → `$v`) hands back a cell over a
            // buffer the caller's arg temp then frees → the assoc scramble /
            // borrowed-buffer UAF. Gated by Ownership::returnBorrowsObj so owned
            // producers (call/new/concat/owned-local) keep their fresh +1.
            if ($retKind === \Compile\Mir\Ownership::RET_CELL_PAYLOAD) {
                $out .= $this->retainCellPayload($v);
            }
            // An UNKNOWN value may ALREADY be a tagged cell (an element read out
            // of a bare-`array` slot). boxToCell would int-box it a second time.
            if ($v->type->kind === Type::KIND_UNKNOWN) {
                // …and being a cell, the caller's `__mir_cell_drop` of a
                // discarded result would free a payload this function only
                // BORROWED. retainCellPayload can't see it (an unknown names no
                // rc kind), so retain by runtime tag — a no-op for a scalar cell.
                if ($retKind === \Compile\Mir\Ownership::RET_CELL_TAG) {
                    // By a probe-boxed copy: the erased word may be a raw buffer,
                    // which the tag retain alone leaves uncounted.
                    $this->rt->needsRc = true;
                    $this->rt->needsStrRc = true;
                    $out .= $this->coerceToI64();
                    $sv = $this->lastValue;
                    $out .= $this->boxUnknownShallowIr();
                    $out .= '  call void @__mir_cell_retain(i64 ' . $this->lastValue . ")\n";
                    $this->lastValue = $sv;
                    $this->lastValueType = 'i64';
                }
                // The probe, as for every other erased word crossing into a
                // cell: a raw buffer int-boxed read back as an integer.
                $out .= $this->boxUnknownShallowIr();
            } else {
                // `$v` so a rebuilt concrete-element array releases its source.
                $out .= $this->boxToCell($v->type, $v);
            }
        } else {
            // A BORROWED cell handed back from a `: mixed` fn — `return
            // self::$stack[$n-1]` off a `/** @var array<int,mixed> */` static
            // prop. The value is already a cell so the boxing branch above never
            // ran, and Ownership::returnBorrowsObj names no rc kind for a cell, so
            // nothing retained it: the caller's `__mir_cell_drop` of a DISCARDED
            // result then freed an element still in the array (use-after-free on
            // the next read). Retain by runtime tag — a no-op for a scalar cell.
            if ($retKind === \Compile\Mir\Ownership::RET_CELL_TAG) {
                $this->rt->needsRc = true;
                $this->rt->needsStrRc = true;
                $out .= $this->coerceToI64();
                $out .= '  call void @__mir_cell_retain(i64 ' . $this->lastValue . ")\n";
            }
            // A cell value returned where the declared type is concrete
            // (`return $mixed[$i]` from a `: int` fn) must be unboxed — else the
            // tagged bits flow back as the result (a boxed int read as a raw
            // i64). Mirrors the cell→param unboxing.
            if ($v->type->kind === Type::KIND_CELL && $this->frame->returnType !== null) {
                $out .= $this->coerceToI64();
                $retCell = $this->lastValue;
                $out .= $this->unboxCellToType($this->frame->returnType);
                // A SCALAR unbox copies the value out; a fresh cell (a call or
                // a numeric op's +1 — a counted box past the inline int form) is
                // dead from here. A string / array unbox hands the payload itself
                // back, which the cell's count is what keeps alive.
                $rk = $this->frame->returnType->kind;
                if (($rk === Type::KIND_INT || $rk === Type::KIND_FLOAT || $rk === Type::KIND_BOOL)
                    && $this->isFreshCellTemp($v)) {
                    $unboxed = $this->lastValue;
                    $unboxedType = $this->lastValueType;
                    $out .= $this->rcReleaseReg($retCell, 'cell');
                    $this->lastValue = $unboxed;
                    $this->lastValueType = $unboxedType;
                }
            }
            // …and an ERASED value into a STRING / ARRAY return, on the terms
            // {@see unboxCellArg} gives the call-argument sink: those unboxes are
            // the identity on a raw pointer, so the boxed and raw shapes share
            // one path. `return $this->progress` off an unhinted property
            // (`@var null|T::*` erases) handed the tagged word back as a string
            // pointer, and the +1 below retained through the tag bits.
            if ($v->type->kind === Type::KIND_UNKNOWN && $this->frame->returnType !== null
                && ($this->frame->returnType->kind === Type::KIND_STRING
                    || $this->frame->returnType->isArray())) {
                $out .= $this->coerceToI64();
                $out .= $this->unboxCellToType($this->frame->returnType);
            }
            // An array whose ELEMENTS are cells (an `iterable` / `mixed` / bare
            // `array` value) returned under a CONCRETE element claim — `sort(
            // iterable $o): array` + `@return list<FixerOptionInterface>` — is
            // conformed to that claim ({@see __mir_array_conform}, a no-op on a
            // buffer not hinted CELL): the caller reads the elements raw.
            $ck = $this->returnConformKind($v->type);
            if ($ck !== null) {
                $out .= $this->coerceToI64();
                $cp = $this->ssa->allocReg();
                $out .= '  ' . $cp . ' = inttoptr i64 ' . $this->lastValue . " to ptr\n";
                $out .= '  call void @__mir_array_conform(ptr ' . $cp . ', i64 ' . (string)$ck . ")\n";
            }
            // A FLOAT value returned from an `: int` function is CONVERTED, not
            // reinterpreted. The i64 carrier below is a BITCAST (a float rides
            // its raw bits and the caller bitcasts back), so without an explicit
            // fptosi first the caller reads the double's bit pattern as an
            // integer: `function f(): int { return 25.0; }` handed back
            // 4627730092099895296. Mirrors the cell unboxing just above — the
            // declared type is what the caller assumes.
            if ($v->type->kind === Type::KIND_FLOAT
                && $this->frame->returnType !== null
                && $this->frame->returnType->kind === Type::KIND_INT) {
                $out .= $this->coerceTo('i64');
            }
            // …and an INT from a `: float` one is CONVERTED the same way: the
            // carrier bitcasts, so the caller read the integer's bits as a double.
            if ($v->type->kind === Type::KIND_INT
                && $this->frame->returnType !== null
                && $this->frame->returnType->kind === Type::KIND_FLOAT) {
                $out .= $this->coerceTo('double');
            }
            // ABI: every fn returns i64. Coerce float / ptr through
            // the i64 carrier.
            $out .= $this->coerceToI64();
            // +1 return convention: a borrowed obj (param / alias /
            // property / array read) is retained so the caller owns a
            // reference. Owned producers (`new`, call return) and
            // owned-local transfers are already +1. The declared return type
            // is the fallback: it is what the CALLER assumes ({@see
            // Ownership::returnOwnershipType}).
            if ($retKind === \Compile\Mir\Ownership::RET_OBJ) {
                // rcRetainByType reads every call as a +1 transfer.
                $out .= $this->rcRetainReg($this->lastValue, 'obj');
            } elseif ($retKind === \Compile\Mir\Ownership::RET_TYPED) {
                $out .= $this->rcRetainByType($v, $this->lastValue, $this->frame->returnType);
            } elseif ($retKind === \Compile\Mir\Ownership::RET_ERASED) {
                // An erased array handed back as it stands — a raw buffer or a
                // tagged cell — takes its +1 by tag: the caller owns what it stores.
                $out .= $this->rcRetainReg($this->lastValue, \Compile\Mir\Ownership::ERASED_ARR);
            }
        }
        // An object rides RAW under the uniform closure ABI, and a raw 0 would read
        // as the float 0.0 a cell-returning closure also hands back as word 0. A
        // null object is therefore returned as the tagged NULL cell; a typed caller
        // maps it back ({@see EmitLlvmCalls::emitInvoke}).
        if ($this->frame->isClosure || $this->frame->isTrampoline) {
            $ok = $v->type->kind === Type::KIND_OBJ || $v->type->kind === Type::KIND_CLOSURE
                || ($this->frame->returnType !== null && ($this->frame->returnType->kind === Type::KIND_OBJ
                    || $this->frame->returnType->kind === Type::KIND_CLOSURE));
            if ($ok) {
                $z = $this->ssa->allocReg();
                $out .= '  ' . $z . ' = icmp eq i64 ' . $this->lastValue . ", 0\n";
                $sel = $this->ssa->allocReg();
                $out .= '  ' . $sel . ' = select i1 ' . $z . ', i64 ' . (string)\Compile\MemoryAbi::CELL_NULL
                    . ', i64 ' . $this->lastValue . "\n";
                $this->lastValue = $sel;
                $this->lastValueType = 'i64';
            }
        }
        return $this->finishReturn($out, $this->lastValue, $this->retLeave($r, $ownMoved, $this->lastValue, $leave));
    }

    /**
     * Emit a function return, first running any enclosing `finally` bodies
     * (innermost first) — PHP runs `finally` on the return path. The return
     * value is already computed into `$valReg` (evaluated BEFORE finally, per
     * PHP order); `$leave` (arena_leave + rc cleanup) trails so locals stay
     * live during finally. finallyStack is cleared while inlining so a `return`
     * inside a finally exits directly (a finally-return overrides).
     */
    private function finishReturn(string $out, string $valReg, string $leave): string
    {
        $out .= $this->emitPendingDiscard();
        $out .= $this->emitFinallysLeaving($this->cf->finallyCount());
        // The finally bodies left their own last value behind; the sink guard
        // must see what `ret` carries.
        $this->noteCellSinkStored($valReg);
        return $out . $leave
             . '  ret i64 ' . $valReg . "\n" . $this->emitDeadLabel();
    }


    /**
     * Does {@see emitReturn} REBUILD the returned array into a fresh cell array?
     * True for every arm below that reaches
     * {@see EmitLlvmBuiltins::emitAssocToCellArrayUnified} — a concrete-element
     * vec/assoc under a cellify boundary, a `mixed`/union declared return, or the
     * uniform closure ABI. Drives the transfer-exemption above: what is handed
     * back is the rebuild, so the source is dead on this path.
     */
    private function returnRebuildsArray(?Node $v): bool
    {
        if ($v === null) { return false; }
        $t = $v->type;
        if (!$t->isArray()) { return false; }
        $el = $t->element;
        if ($el === null || $el->kind === Type::KIND_CELL
            || $el->kind === Type::KIND_UNKNOWN) { return false; }
        if (\Compile\Mir\Ownership::needsCellify($this->frame->returnType, $t)) { return true; }
        $rt = $this->frame->returnType;
        if ($rt !== null && $rt->kind === Type::KIND_CELL) { return true; }
        return ($this->frame->isClosure || $this->frame->isTrampoline
            || $this->frame->returnType->kind === Type::KIND_UNKNOWN)
            && \Compile\Mir\Ownership::cellBoxableKind($t);
    }


    /**
     * Strip a NaN tag off a by-value bare-`array` param on entry: its slot is
     * read as a RAW buffer pointer throughout the body. The identity on a raw
     * pointer (every userspace address fits the 48 payload bits). Not for a
     * param PROMOTED to a cell, whose tag is the point.
     */
    /**
     * The prologue COPY of a by-value array param the body mutates in place
     * ({@see \Compile\Mir\VecCopyOnAssign::paramCopiedOnEntry}) — a named
     * function's and a closure's alike, so an `unset($a[$k])` / `$a[] = …` on a
     * closure param no longer reaches the caller's buffer.
     */
    private function paramEntryCopyIr(\Compile\Mir\Param $p, string $slot): string
    {
        $out = '';
        $ld = $this->ssa->allocReg();
        $out .= '  ' . $ld . ' = load i64, ptr ' . $slot . "\n";
        // A param promoted to a cell ({@see arrayHintedEntryMask} skips it) still ARRIVES tagged — a NULL cell
        // for an omitted `?array` — and copying that word dereferenced the tag. Strip it: the identity on a raw
        // pointer, 0 for a null, and the box-back planted at body entry re-tags the copy.
        $mk = $this->ssa->allocReg();
        $out .= '  ' . $mk . ' = and i64 ' . $ld . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n";
        $lp = $this->ssa->allocReg();
        $out .= '  ' . $lp . ' = inttoptr i64 ' . $mk . " to ptr\n";
        $cp = $this->ssa->allocReg();
        if (($et = $p->type->element) !== null && $et->kind === Type::KIND_CELL) {
            // vec[cell] / assoc[*,cell]: elements are all NaN-boxed, so
            // a tag-aware copy separates each boxed-array element (a
            // nested `$x[0][] = …` on a het `[[1,2], "s"]` would else
            // share the inner array). Safe only here — raw vecs can't
            // be tag-inspected (a large/neg int could look boxed).
            $out .= '  ' . $cp . ' = call ptr @__mir_array_copy_cells(ptr ' . $lp . ")\n";
        } else {
            // The copy is the frame's own, released by the param's type: its
            // LEAF level adopts by that type's flavor (the levels above are
            // fresh inner copies the outer owns outright).
            $depth = $this->arrayCopyDepth($p->type);
            if ($depth < 0) { $depth = 0; }
            $leaf = $p->type;
            for ($d = 0; $d < $depth && $leaf->element !== null; $d = $d + 1) { $leaf = $leaf->element; }
            // A leaf whose elements are arrays co-owns them as the param's drop walks them
            // (`release_ownel_arrstr` for `array<string, string[]>`, {@see Ownership::arrayRetainFlavor}):
            // the repr adopt reads elements no producer stamped and took the buffer alone.
            $flavor = $this->discardReleaseFlavor($leaf);
            if (($flavor === 'vec' || $flavor === 'assoc') && $leaf->element !== null && $leaf->element->kind === Type::KIND_ARRAY) {
                $flavor = $this->own->nestedArrFlavor($leaf->element, $flavor);
            }
            $sym = '@__mir_array_copy_deep' . $this->ownerVariantSuffix($flavor);
            $out .= '  ' . $cp . ' = call ptr ' . $sym . '(ptr ' . $lp
                  . ', i64 ' . (string)$depth . ")\n";
        }
        $ci = $this->ssa->allocReg();
        $out .= '  ' . $ci . ' = ptrtoint ptr ' . $cp . " to i64\n";
        $out .= '  store i64 ' . $ci . ', ptr ' . $slot . "\n";
        return $out;
    }

    /**
     * The callee half of the uniform closure ABI ({@see EmitLlvmCalls::closureArgRepr}):
     * every caller hands an rc object, an object union or a closure value
     * over as its object CELL, so a param DECLARED one strips the tag on
     * entry. The identity on a raw pointer (a direct runtime caller), so it
     * is unconditional. An enum param keeps its ordinal (no caller boxes one).
     */
    private function closurePtrParamMask(\Compile\Mir\Param $p, string $slot): string
    {
        if ($p->byRef) { return ''; }
        $t = $p->type;
        $k = $t->kind;
        if ($k === Type::KIND_OBJ) {
            if ($this->isEnumType($t)) { return ''; }
        } elseif ($k !== Type::KIND_UNION && $k !== Type::KIND_CLOSURE) {
            return '';
        }
        $rw = $this->ssa->allocReg();
        $mk = $this->ssa->allocReg();
        return '  ' . $rw . ' = load i64, ptr ' . $slot . "\n"
            . '  ' . $mk . ' = and i64 ' . $rw . ', ' . (string)\Compile\MemoryAbi::CELL_PAYLOAD_MASK . "\n"
            . '  store i64 ' . $mk . ', ptr ' . $slot . "\n";
    }

    private function arrayHintedEntryMask(\Compile\Mir\Param $p, string $slot): string
    {
        // A variadic pack is an array whatever its declaration says (the
        // forwarding `__fa` of an unresolved first-class callable has no hint).
        if ($p->byRef || !($p->arrayHinted || $p->variadic) || $p->type->kind === Type::KIND_CELL) { return ''; }
        $rw = $this->ssa->allocReg();
        $mk = $this->ssa->allocReg();
        return '  ' . $rw . ' = load i64, ptr ' . $slot . "\n"
            . '  ' . $mk . ' = and i64 ' . $rw . ", 281474976710655\n"
            . '  store i64 ' . $mk . ', ptr ' . $slot . "\n";
    }
    /**
     * The trailing parameters of closure `$fn` that carry a default, by FULL
     * param index (captures first), and a trailing variadic (omitted = an
     * empty pack).
     *
     * @return array<int, bool>
     */
    private function closureOptionalParams(\Compile\Mir\FunctionDef $fn, int $capCnt): array
    {
        $out = [];
        for ($pi = $capCnt; $pi < \count($fn->params); $pi = $pi + 1) {
            $pp = $fn->params[$pi];
            // An omitted variadic is an EMPTY pack, never a missing slot.
            if ($pp->variadic) { $out[$pi] = true; break; }
            if ($pp->default !== null) { $out[$pi] = true; }
        }
        return $out;
    }

    /**
     * The closure ABI carries no arity, so a caller that cannot name the
     * closure it calls — a `callable` in a PRELUDE body (`array_map`, `usort`),
     * which is linkonce_odr and may not list one module's closures — used to
     * leave every omitted optional parameter to whatever the register held:
     * `array_map('trim', …)` trimmed with a garbage character mask.
     *
     * Such a caller now stores the fn it calls and how many arguments it wrote
     * ({@see EmitLlvmCalls::emitClosureStructInvoke}); here, FIRST, before any
     * nested call can overwrite the pair, the closure takes it. The pair counts
     * only when it names THIS closure — a caller that did not store (a runtime
     * helper, a direct call that padded every argument itself) leaves the
     * arguments as passed — and it is consumed, so it can never apply twice.
     * Each omitted optional parameter then takes its default, evaluated only
     * when it is actually omitted.
     *
     * @param array<int, bool> $optIdx
     */
    private function closureArityPrologue(\Compile\Mir\FunctionDef $fn, int $capCnt, array $optIdx): string
    {
        $this->rt->needsCloArgc = true;
        $self = '@manticore_' . $this->mangle($fn->name);
        $cf = $this->ssa->allocReg();
        $me = $this->ssa->allocReg();
        $ca = $this->ssa->allocReg();
        $out  = '  ' . $cf . " = load i64, ptr @__mir_clo_fp\n";
        $out .= '  ' . $me . ' = icmp eq i64 ' . $cf . ', ptrtoint (ptr ' . $self . " to i64)\n";
        $out .= '  ' . $ca . " = load i64, ptr @__mir_clo_argc\n";
        $out .= "  store i64 0, ptr @__mir_clo_fp\n";
        foreach ($optIdx as $pi => $_) {
            $pp = $fn->params[$pi];
            $name = '%arg.' . $pp->name;
            $slot = $this->ssa->allocReg();
            $out .= '  ' . $slot . " = alloca i64\n";
            $out .= '  store i64 ' . $name . '.in, ptr ' . $slot . "\n";
            $short = $this->ssa->allocReg();
            $out .= '  ' . $short . ' = icmp ule i64 ' . $ca . ', ' . (string)($pi - $capCnt) . "\n";
            $use = $this->ssa->allocReg();
            $out .= '  ' . $use . ' = and i1 ' . $me . ', ' . $short . "\n";
            $defL = $this->ssa->allocLabel('cdef');
            $joinL = $this->ssa->allocLabel('cdef.join');
            $out .= '  br i1 ' . $use . ', label %' . $defL . ', label %' . $joinL . "\n";
            $out .= $defL . ":\n";
            $def = $pp->variadic ? new \Compile\Mir\ArrayLit([], $pp->type) : $pp->default;
            if ($def === null) { $def = new \Compile\Mir\NullConst(Type::null_()); }
            $out .= $this->emitNode($def);
            if ($pp->byRef) {
                // A by-ref slot is an ADDRESS: back the default with a slot of
                // its own, exactly as a padding caller does.
                $out .= $this->coerceToI64();
                $bs = $this->ssa->allocReg();
                $out .= '  ' . $bs . " = alloca i64\n";
                $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $bs . "\n";
                $ba = $this->ssa->allocReg();
                $out .= '  ' . $ba . ' = ptrtoint ptr ' . $bs . " to i64\n";
                $this->lastValue = $ba;
            } else {
                $out .= $this->closureArgRepr($def->type, $pp->type);
            }
            $out .= '  store i64 ' . $this->lastValue . ', ptr ' . $slot . "\n";
            $out .= '  br label %' . $joinL . "\n";
            $out .= $joinL . ":\n";
            $out .= '  ' . $name . ' = load i64, ptr ' . $slot . "\n";
        }
        return $out;
    }

    /**
     * The blocking-offload pool: one worker body, one start helper
     * ({@see \Compile\MemoryAbi::OFFLOAD_JOB_SIZE}). The worker reads 8-byte job
     * pointers off the submit pipe, runs one libc call per job, stores ret and
     * errno into the record and writes the same pointer to the done pipe. It
     * touches its own stack, the job record and libc — never PHP state.
     *
     * Per-OS constants are picked at RUN time off the `@__error` weak null test
     * (non-null ⇒ Darwin): SIG_BLOCK is 1 on Darwin, 0 on glibc/musl; SIG_SETMASK
     * is 3 on Darwin, 2 on glibc/musl; PTHREAD_CREATE_DETACHED is 2 on Darwin, 1 on glibc/musl.
     */
    private function offloadRuntime(): string
    {
        $o = "define ptr @__mc_pool_errno_ptr() {\nentry:\n";
        $o .= "  %dar = icmp ne ptr @__error, null\n";
        $o .= "  br i1 %dar, label %d, label %g\n";
        $o .= "d:\n  %pd = call ptr @__error()\n  br label %r\n";
        $o .= "g:\n  %pg = call ptr @__errno_location()\n  br label %r\n";
        $o .= "r:\n  %p = phi ptr [ %pd, %d ], [ %pg, %g ]\n";
        $o .= "  ret ptr %p\n}\n";

        $o .= $this->offloadDirRuntime();

        $o .= "define ptr @__mc_pool_worker(ptr %arg) {\nentry:\n";
        $o .= "  %s64 = load i64, ptr %arg\n";
        $o .= "  %dp = getelementptr inbounds i8, ptr %arg, i64 8\n";
        $o .= "  %d64 = load i64, ptr %dp\n";
        $o .= "  call void @free(ptr %arg)\n";
        $o .= "  %sub = trunc i64 %s64 to i32\n";
        $o .= "  %done = trunc i64 %d64 to i32\n";
        $o .= "  %set = alloca [128 x i8], align 8\n";
        $o .= "  %slot = alloca ptr, align 8\n";
        $o .= "  %sf = call i32 @sigfillset(ptr %set)\n";
        $o .= "  %dar = icmp ne ptr @__error, null\n";
        $o .= "  %how = select i1 %dar, i32 1, i32 0\n";
        $o .= "  %sm = call i32 @pthread_sigmask(i32 %how, ptr %set, ptr null)\n";
        $o .= "  %ep = call ptr @__mc_pool_errno_ptr()\n";
        $o .= "  br label %loop\n";
        $o .= "loop:\n";
        $o .= "  %n = call i64 @read(i32 %sub, ptr %slot, i64 8)\n";
        $o .= "  %ok = icmp eq i64 %n, 8\n";
        $o .= "  br i1 %ok, label %run, label %rderr\n";
        $o .= "rderr:\n";
        $o .= "  %neg = icmp slt i64 %n, 0\n";
        $o .= "  br i1 %neg, label %intr, label %exit\n";
        $o .= "intr:\n";
        $o .= "  %e0 = load i32, ptr %ep\n";
        $o .= "  %isintr = icmp eq i32 %e0, 4\n";
        $o .= "  br i1 %isintr, label %loop, label %exit\n";
        $o .= "run:\n";
        $o .= "  %job = load ptr, ptr %slot\n";
        $o .= '  %opp = getelementptr inbounds i8, ptr %job, i64 ' . \Compile\MemoryAbi::OFFLOAD_OP . "\n";
        $o .= "  %op = load i64, ptr %opp\n";
        for ($i = 0; $i < 5; $i++) {
            $off = \Compile\MemoryAbi::OFFLOAD_ARG0 + 8 * $i;
            $o .= '  %ap' . $i . ' = getelementptr inbounds i8, ptr %job, i64 ' . $off . "\n";
            $o .= '  %a' . $i . ' = load i64, ptr %ap' . $i . "\n";
            $o .= '  %p' . $i . ' = inttoptr i64 %a' . $i . " to ptr\n";
            $o .= '  %w' . $i . ' = trunc i64 %a' . $i . " to i32\n";
        }
        // errno cleared first: readdir's end-of-directory is NULL with errno 0.
        $o .= "  store i32 0, ptr %ep\n";
        /** @var array<string, int> $codes */
        $codes = [
            'NOP' => \Compile\MemoryAbi::OFFLOAD_OP_NOP,
            'FOPEN' => \Compile\MemoryAbi::OFFLOAD_OP_FOPEN,
            'FREAD' => \Compile\MemoryAbi::OFFLOAD_OP_FREAD,
            'FWRITE' => \Compile\MemoryAbi::OFFLOAD_OP_FWRITE,
            'FFLUSH' => \Compile\MemoryAbi::OFFLOAD_OP_FFLUSH,
            'FCLOSE' => \Compile\MemoryAbi::OFFLOAD_OP_FCLOSE,
            'FSYNC' => \Compile\MemoryAbi::OFFLOAD_OP_FSYNC,
            'STAT' => \Compile\MemoryAbi::OFFLOAD_OP_STAT,
            'LSTAT' => \Compile\MemoryAbi::OFFLOAD_OP_LSTAT,
            'OPENDIR' => \Compile\MemoryAbi::OFFLOAD_OP_OPENDIR,
            'READDIR' => \Compile\MemoryAbi::OFFLOAD_OP_READDIR,
            'CLOSEDIR' => \Compile\MemoryAbi::OFFLOAD_OP_CLOSEDIR,
            'UNLINK' => \Compile\MemoryAbi::OFFLOAD_OP_UNLINK,
            'RENAME' => \Compile\MemoryAbi::OFFLOAD_OP_RENAME,
            'MKDIR' => \Compile\MemoryAbi::OFFLOAD_OP_MKDIR,
            'RMDIR' => \Compile\MemoryAbi::OFFLOAD_OP_RMDIR,
            'GETADDRINFO' => \Compile\MemoryAbi::OFFLOAD_OP_GETADDRINFO,
            'OPEN' => \Compile\MemoryAbi::OFFLOAD_OP_OPEN,
            'READDIR_NAME' => \Compile\MemoryAbi::OFFLOAD_OP_READDIR_NAME,
            'SCANDIR' => \Compile\MemoryAbi::OFFLOAD_OP_SCANDIR,
        ];
        /** @var array<string, string> $calls */
        $calls = [
            'NOP' => 'add i64 %a0, 0',
            'FOPEN' => 'call ptr @fopen(ptr %p0, ptr %p1)',
            'FREAD' => 'call i64 @fread(ptr %p0, i64 1, i64 %a1, ptr %p2)',
            'FWRITE' => 'call i64 @fwrite(ptr %p0, i64 1, i64 %a1, ptr %p2)',
            'FFLUSH' => 'call i32 @fflush(ptr %p0)',
            'FCLOSE' => 'call i32 @fclose(ptr %p0)',
            'FSYNC' => 'call i32 @fsync(i32 %w0)',
            'STAT' => 'call i32 @stat(ptr %p0, ptr %p1)',
            'LSTAT' => 'call i32 @lstat(ptr %p0, ptr %p1)',
            'OPENDIR' => 'call ptr @opendir(ptr %p0)',
            'READDIR' => 'call ptr @readdir(ptr %p0)',
            'CLOSEDIR' => 'call i32 @closedir(ptr %p0)',
            'UNLINK' => 'call i32 @unlink(ptr %p0)',
            'RENAME' => 'call i32 @rename(ptr %p0, ptr %p1)',
            'MKDIR' => 'call i32 @mkdir(ptr %p0, i32 %w1)',
            'RMDIR' => 'call i32 @rmdir(ptr %p0)',
            'GETADDRINFO' => 'call i32 @getaddrinfo(ptr %p0, ptr %p1, ptr %p2, ptr %p3)',
            'OPEN' => 'call i32 (ptr, i32, ...) @open(ptr %p0, i32 %w1, i32 %w2)',
            'READDIR_NAME' => 'call i64 @__mc_pool_readdir_name(ptr %p0, ptr %p1, i64 %a2)',
            'SCANDIR' => 'call i64 @__mc_pool_scandir(ptr %p0, ptr %p1)',
        ];
        /** @var array<string, string> $kinds */
        $kinds = [
            'NOP' => 'i64', 'FOPEN' => 'ptr', 'FREAD' => 'i64', 'FWRITE' => 'i64',
            'FFLUSH' => 'i32', 'FCLOSE' => 'i32', 'FSYNC' => 'i32', 'STAT' => 'i32',
            'LSTAT' => 'i32', 'OPENDIR' => 'ptr', 'READDIR' => 'ptr', 'CLOSEDIR' => 'i32',
            'UNLINK' => 'i32', 'RENAME' => 'i32', 'MKDIR' => 'i32', 'RMDIR' => 'i32',
            'GETADDRINFO' => 'i32', 'OPEN' => 'i32', 'READDIR_NAME' => 'i64', 'SCANDIR' => 'i64',
        ];
        $o .= "  switch i64 %op, label %unknown [\n";
        foreach ($codes as $name => $code) {
            $o .= '    i64 ' . $code . ', label %op.' . $name . "\n";
        }
        $o .= "  ]\n";
        $phi = '';
        foreach ($calls as $name => $call) {
            $kind = $kinds[$name];
            $o .= 'op.' . $name . ":\n";
            if ($kind === 'i64') {
                $o .= '  %r' . $name . ' = ' . $call . "\n";
            } else {
                $o .= '  %c' . $name . ' = ' . $call . "\n";
                if ($kind === 'ptr') {
                    $o .= '  %r' . $name . ' = ptrtoint ptr %c' . $name . " to i64\n";
                } else {
                    $o .= '  %r' . $name . ' = sext i32 %c' . $name . " to i64\n";
                }
            }
            $o .= "  br label %store\n";
            $phi .= '[ %r' . $name . ', %op.' . $name . ' ], ';
        }
        $o .= "unknown:\n  br label %store\n";
        $phi .= '[ -1, %unknown ]';
        $o .= "store:\n";
        $o .= '  %ret = phi i64 ' . $phi . "\n";
        $o .= "  %err = load i32, ptr %ep\n";
        $o .= "  %err64 = sext i32 %err to i64\n";
        $o .= '  %rp = getelementptr inbounds i8, ptr %job, i64 ' . \Compile\MemoryAbi::OFFLOAD_RET . "\n";
        $o .= "  store i64 %ret, ptr %rp\n";
        $o .= '  %xp = getelementptr inbounds i8, ptr %job, i64 ' . \Compile\MemoryAbi::OFFLOAD_ERR . "\n";
        $o .= "  store i64 %err64, ptr %xp\n";
        $o .= "  br label %post\n";
        $o .= "post:\n";
        $o .= "  %wn = call i64 @write(i32 %done, ptr %slot, i64 8)\n";
        $o .= "  %wok = icmp eq i64 %wn, 8\n";
        $o .= "  br i1 %wok, label %loop, label %werr\n";
        $o .= "werr:\n";
        $o .= "  %e1 = load i32, ptr %ep\n";
        $o .= "  %wintr = icmp eq i32 %e1, 4\n";
        $o .= "  br i1 %wintr, label %post, label %exit\n";
        $o .= "exit:\n  ret ptr null\n}\n";

        $o .= "define i64 @__mc_pool_start(i64 %sub, i64 %done) {\nentry:\n";
        $o .= "  %attr = alloca [128 x i8], align 8\n";
        $o .= "  %tid = alloca i64, align 8\n";
        $o .= "  %all = alloca [128 x i8], align 8\n";
        $o .= "  %old = alloca [128 x i8], align 8\n";
        $o .= "  %arg = call ptr @malloc(i64 16)\n";
        $o .= "  store i64 %sub, ptr %arg\n";
        $o .= "  %dp = getelementptr inbounds i8, ptr %arg, i64 8\n";
        $o .= "  store i64 %done, ptr %dp\n";
        $o .= "  %dar = icmp ne ptr @__error, null\n";
        $o .= "  %det = select i1 %dar, i32 2, i32 1\n";
        $o .= "  %i0 = call i32 @pthread_attr_init(ptr %attr)\n";
        $o .= "  %i1 = call i32 @pthread_attr_setstacksize(ptr %attr, i64 524288)\n";
        $o .= "  %i2 = call i32 @pthread_attr_setdetachstate(ptr %attr, i32 %det)\n";
        // The thread is born with every signal blocked: a signal the creator
        // blocks for pcntl but the new thread does not yet would run its default
        // action on the worker before the worker's own mask is set.
        $o .= "  %blk = select i1 %dar, i32 1, i32 0\n";
        $o .= "  %setm = select i1 %dar, i32 3, i32 2\n";
        $o .= "  %sf = call i32 @sigfillset(ptr %all)\n";
        $o .= "  %m0 = call i32 @pthread_sigmask(i32 %blk, ptr %all, ptr %old)\n";
        $o .= "  %rc = call i32 @pthread_create(ptr %tid, ptr %attr, ptr @__mc_pool_worker, ptr %arg)\n";
        $o .= "  %m1 = call i32 @pthread_sigmask(i32 %setm, ptr %old, ptr null)\n";
        $o .= "  %i3 = call i32 @pthread_attr_destroy(ptr %attr)\n";
        $o .= "  %bad = icmp ne i32 %rc, 0\n";
        $o .= "  br i1 %bad, label %fail, label %ok\n";
        $o .= "fail:\n  call void @free(ptr %arg)\n  br label %ok\n";
        $o .= "ok:\n  %r = sext i32 %rc to i64\n  ret i64 %r\n}\n";
        return $o;
    }

    /**
     * The worker's directory ops. d_name sits at byte 21 of a Darwin dirent and
     * 19 of a glibc/musl one. `__mc_pool_readdir_name(dir, buf, cap)` copies the
     * next name into the caller's buffer (a sibling's readdir on the same DIR
     * reuses the dirent) and answers its length, -1 at the end. `__mc_pool_scandir
     * (path, slot)` reads a whole directory in one job: the names, each ending in
     * NUL, go to a malloc'd buffer stored at slot; the answer is its byte length,
     * -1 when the directory cannot be opened or the buffer cannot grow.
     */
    private function offloadDirRuntime(): string
    {
        $o = "define ptr @__mc_pool_dname(ptr %e) {\nentry:\n";
        $o .= "  %dar = icmp ne ptr @__error, null\n";
        $o .= "  %off = select i1 %dar, i64 21, i64 19\n";
        $o .= "  %p = getelementptr inbounds i8, ptr %e, i64 %off\n";
        $o .= "  ret ptr %p\n}\n";

        $o .= "define i64 @__mc_pool_readdir_name(ptr %dir, ptr %buf, i64 %cap) {\nentry:\n";
        $o .= "  %e = call ptr @readdir(ptr %dir)\n";
        $o .= "  %z = icmp eq ptr %e, null\n";
        $o .= "  br i1 %z, label %end, label %got\n";
        $o .= "end:\n  ret i64 -1\n";
        $o .= "got:\n";
        $o .= "  %nm = call ptr @__mc_pool_dname(ptr %e)\n";
        $o .= "  %len = call i64 @strlen(ptr %nm)\n";
        $o .= "  %lim = sub i64 %cap, 1\n";
        $o .= "  %big = icmp ugt i64 %len, %lim\n";
        $o .= "  %n = select i1 %big, i64 %lim, i64 %len\n";
        $o .= "  %cp = call ptr @memcpy(ptr %buf, ptr %nm, i64 %n)\n";
        $o .= "  %t = getelementptr inbounds i8, ptr %buf, i64 %n\n";
        $o .= "  store i8 0, ptr %t\n";
        $o .= "  ret i64 %n\n}\n";

        $o .= "define i64 @__mc_pool_scandir(ptr %path, ptr %slot) {\nentry:\n";
        $o .= "  %d = call ptr @opendir(ptr %path)\n";
        $o .= "  %dz = icmp eq ptr %d, null\n";
        $o .= "  br i1 %dz, label %fail, label %open\n";
        $o .= "fail:\n  ret i64 -1\n";
        $o .= "open:\n";
        $o .= "  %b0 = call ptr @malloc(i64 4096)\n";
        $o .= "  %bz = icmp eq ptr %b0, null\n";
        $o .= "  br i1 %bz, label %nomem, label %loop\n";
        $o .= "loop:\n";
        $o .= "  %buf = phi ptr [ %b0, %open ], [ %nb, %copy ]\n";
        $o .= "  %cap = phi i64 [ 4096, %open ], [ %ncap, %copy ]\n";
        $o .= "  %used = phi i64 [ 0, %open ], [ %need, %copy ]\n";
        $o .= "  %e = call ptr @readdir(ptr %d)\n";
        $o .= "  %ez = icmp eq ptr %e, null\n";
        $o .= "  br i1 %ez, label %done, label %entry1\n";
        $o .= "entry1:\n";
        $o .= "  %nm = call ptr @__mc_pool_dname(ptr %e)\n";
        $o .= "  %len = call i64 @strlen(ptr %nm)\n";
        $o .= "  %len1 = add i64 %len, 1\n";
        $o .= "  %need = add i64 %used, %len1\n";
        $o .= "  %fits = icmp ule i64 %need, %cap\n";
        $o .= "  br i1 %fits, label %copy, label %grow\n";
        $o .= "grow:\n";
        $o .= "  %dbl = shl i64 %cap, 1\n";
        $o .= "  %enough = icmp uge i64 %dbl, %need\n";
        $o .= "  %gcap = select i1 %enough, i64 %dbl, i64 %need\n";
        $o .= "  %gb = call ptr @realloc(ptr %buf, i64 %gcap)\n";
        $o .= "  %gz = icmp eq ptr %gb, null\n";
        $o .= "  br i1 %gz, label %gfail, label %copy\n";
        $o .= "gfail:\n";
        $o .= "  call void @free(ptr %buf)\n";
        $o .= "  br label %nomem\n";
        $o .= "copy:\n";
        $o .= "  %nb = phi ptr [ %buf, %entry1 ], [ %gb, %grow ]\n";
        $o .= "  %ncap = phi i64 [ %cap, %entry1 ], [ %gcap, %grow ]\n";
        $o .= "  %at = getelementptr inbounds i8, ptr %nb, i64 %used\n";
        $o .= "  %cp = call ptr @memcpy(ptr %at, ptr %nm, i64 %len1)\n";
        $o .= "  br label %loop\n";
        $o .= "nomem:\n";
        $o .= "  %c0 = call i32 @closedir(ptr %d)\n";
        $o .= "  %ep = call ptr @__mc_pool_errno_ptr()\n";
        $o .= "  store i32 12, ptr %ep\n";
        $o .= "  ret i64 -1\n";
        $o .= "done:\n";
        $o .= "  %c1 = call i32 @closedir(ptr %d)\n";
        $o .= "  store ptr %buf, ptr %slot\n";
        $o .= "  ret i64 %used\n}\n";
        return $o;
    }
}
