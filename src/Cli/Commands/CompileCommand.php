<?php

namespace Cli\Commands;

use Cli\Command;
use Cli\Option;
use Cli\ParsedArgs;

/**
 * Compile PHP sources to a native binary (or, with --emit-library, a library
 * object). The static analyzer runs by DEFAULT over the sources and prints its
 * diagnostics to stderr — advisory, NEVER fatal (the build proceeds
 * regardless). `--no-analyze` turns it off; `--analyze` is the (now default)
 * explicit opt-in. Uses the fast AST engine, not the heavy `--deep` lowering.
 */
final class CompileCommand extends Command
{
    public function name(): string { return 'compile'; }

    public function summary(): string { return 'Compile to a native binary (-o <out>); analyzes by default (--no-analyze skips, --analyze-strict gates on errors)'; }

    public function usage(): string { return '[options] <files…|manifest.json> -o <out>'; }

    /** @return \Cli\Option[] */
    public function options(): array
    {
        return \array_merge(CompileOptions::shared(), [
            new Option('analyze', \Cli\ArgParse::FLAG, 'Run the analyzer (default)'),
            new Option('no-analyze', \Cli\ArgParse::FLAG, 'Skip the analyzer'),
            new Option('check', \Cli\ArgParse::FLAG, 'Report every front-end error (parse, lowering, declarations) and stop before type inference and codegen'),
            new Option('all', \Cli\ArgParse::FLAG, 'List unreachable undeclared names too'),
            new Option('analyze-strict', \Cli\ArgParse::FLAG, 'Fail with rc 65 on analyzer errors'),
            new Option('g', \Cli\ArgParse::FLAG, 'With --backend=native: full DWARF (subprograms, inlined frames; line tables and unwind are always on); macOS runs dsymutil'),
            new Option('no-cache', \Cli\ArgParse::FLAG, 'With --backend=native: neither read nor write the compile cache (also NBE_CACHE=0)'),
        ], ProgressOptions::all());
    }

    public function run(ParsedArgs $args): int
    {
        \gc_disable(); // the front end makes no cyclic garbage (CC census: 0 freed); a pass over the live graph is pure cost
        $err = \Compile\Progress::configure($args->value('progress', 'auto'), $args->flag('quiet'), $args->flag('timings'), $args->value('color', 'auto'));
        if ($err !== '') {
            \Manticore\dprint('compile: ' . $err);
            return 64;
        }
        $rc = $this->execute($args);
        \Compile\Progress::finish($rc);
        return $rc;
    }

    private bool $noCache = false;

    private function execute(ParsedArgs $args): int
    {
        if (!\Manticore\apply_compile_args($args)) {
            \Manticore\dprint("compile: failed to parse args (rc=64)");
            return 64;
        }
        \Manticore\apply_default_backend();
        $analyze = !$args->flag("no-analyze") && !\Manticore\CompileArgs::$checkOnly;
        $this->noCache = $args->flag('no-cache');
        $strict = \Manticore\CompileArgs::$strictAnalyze;
        $output = \Manticore\CompileArgs::$output;
        \Manticore\ensure_output_dir($output);

        // Read once, as SourceFile[] (path + contents), so every downstream stage
        // — the analyzer AND the front-end's `parse failed` diagnostics — can name
        // the specific file that broke. Previously we ran resolve_sources() and
        // \Manticore\resolve_source_files() back-to-back and lost the paths on the compile
        // path, so a `bin/manticore compile manticore.json` (or one bad file inside
        // a directory arg) printed `parse failed: expected ';' after expression`
        // with no filename.
        $afiles = \Manticore\resolve_source_files(\Manticore\CompileArgs::$files);
        if ($afiles === null) {
            \Manticore\dprint("compile: source resolution failed — no input read (rc=66)");
            return 66;
        }
        if (\count($afiles) === 0) {
            \Manticore\dprint("compile: source list is empty (rc=66)");
            return 66;
        }
        /** @var string[] $sources */
        $sources = [];
        /** @var string[] $paths */
        $paths = [];
        foreach ($afiles as $sf) {
            $sources[] = \Manticore\__mc_source_contents($sf);
            $paths[] = \Manticore\__mc_source_path($sf);
        }
        \Compile\Progress::counter('files', \count($afiles), \count($afiles));

        if ($analyze) {
            // Advisory by default: any failure inside the analyzer is swallowed so it
            // can NEVER break a build. `--no-analyze` is the escape hatch. With
            // `--analyze-strict`, error-severity findings instead FAIL the compile
            // (rc=65, before codegen) — a lint gate for CI.
            try {
                if (\count($afiles) > 0) {
                    $adiags = \Manticore\perform_analysis($afiles, \Manticore\CompileArgs::$files, false);
                    if (\count($adiags) > 0) {
                        \Compile\Progress::clear();
                        \error_log("\n" . \Analyze\Report::human($adiags));
                    }
                    if ($strict) {
                        $errs = 0;
                        foreach ($adiags as $d) {
                            if ($d->severity === \Analyze\Diagnostic::SEV_ERROR) {
                                $errs = $errs + 1;
                            }
                        }
                        if ($errs > 0) {
                            \Manticore\dprint("compile: analysis found " . (string)$errs . " error(s) (--analyze-strict, rc=65)");
                            return 65;
                        }
                    }
                }
            } catch (\Throwable $e) {
                \Manticore\dprint("analyze: skipped (internal error: " . $e->getMessage() . ")");
            }
        }
        if (\Manticore\CompileArgs::$backend === 'native' && \Manticore\CompileArgs::$emitLibrary) {
            // (the stdlib: programs compile it from source unless NBE_STDLIB names this object)
            \Compile\Native\PrebuiltStdlib::$building = \Manticore\CompileArgs::$runtimeLibrary;
            $rc = self::runNativeLibrary($sources, $paths, $output, $this->noCache);
            if (self::$refusal !== '') {
                \Manticore\dprint('compile: native library: ' . self::$refusal);
            }
            return $rc;
        }
        // Collect bundled-stdlib signatures here (native path: the libc file
        // bindings resolve to real syscalls). compile_via_mir consumes them via
        // the static. A library declares them too; only the stdlib itself
        // (`--runtime`) does not.
        $sigT = \Compile\Stats::begin('stdlib .sig -> extern decls');
        \Manticore\CompileArgs::$externDecls = [];
        if (!\Manticore\import_stdlib_decls(\Manticore\CompileArgs::$emitLibrary, \Manticore\CompileArgs::$runtimeLibrary)) { return 65; }
        \Compile\Stats::step('stdlib .sig -> extern decls', $sigT,
            \count(\Manticore\CompileArgs::$externDecls), -1);
        // NOTE: the bundled PHP stdlib is NOT prepended here. Merging the whole
        // stdlib into every user program both bloats output and crashes the
        // compiler on some stdlib+user combinations (the "stdlib as guest"
        // hazard). The chosen design is a prebuilt stdlib.o linked at the cc step
        // (see discover_stdlib_files / the link tail) — built once, in isolation.
        if (\Manticore\CompileArgs::$checkOnly) {
            return \Manticore\lower_module($sources, null, $paths) === null ? 65 : 0;
        }
        if (\Manticore\CompileArgs::$backend === 'native') {
            return self::runNative($sources, $paths, $output, $this->noCache);
        }
        $ir = \Manticore\compile_with_backend($sources, $paths);
        if ($ir === null) {
            \Manticore\dprint("compile: front-end (parse/typeck/IR) returned null (rc=65)");
            return 65;
        }
        if (\strlen($ir) === 0) {
            \Manticore\dprint("compile: front-end produced empty IR (rc=65)");
            return 65;
        }

        // Staging path for the IR and the intermediate object — the same contract
        // {@see build_target} uses: under --keep-ir they sit next to the target
        // (stable, one per target, never swept from /tmp), otherwise a pid-derived
        // /tmp base that is removed once the target links. Staged files are
        // deliberately LEFT BEHIND on failure: they are the only record of what the
        // compiler emitted for a build that did not finish, and every failure path
        // below names the path it kept.
        //
        // ⚠ These used to leak unconditionally — `compile` wrote /tmp/manticore_<pid>.ll
        // and never removed it, so every compile since the tool existed left its
        // whole module behind. One dev machine had accumulated 56 970 files / 43 GB.
        // `build_target` always cleaned up; only this path did not.
        $keep = \Manticore\CompileArgs::$keepIr;
        $base = $keep ? ($output . ".dbg") : ("/tmp/manticore_" . (string)\Manticore\getpid());
        $llPath = $base . ".ll";
        $objPath = $base . ".o";

        // Library build: assemble straight to the output .o, no link, and NEVER
        // split — `stdlib.o` is one object by contract (its `.sig` describes it, and
        // every consumer links exactly that file). The runtime preamble helpers are
        // linkonce_odr so it coexists with a user program's preamble at link time.
        if (\Manticore\CompileArgs::$emitLibrary) {
            if (!\Manticore\write_file($llPath, \Manticore\with_frame_pointers($ir))) {
                \Manticore\dprint("compile: cannot write " . $llPath . " (rc=73)");
                return 73;
            }
            if ($keep) {
                \Manticore\dprint("compile: kept IR " . $llPath);
            }
            $rcLib = \Manticore\system(
                "clang -O" . \Manticore\clang_opt_level() . \Manticore\clang_tuning_flags() . " -c -x ir " . $llPath . " -o " . $output . " -Wno-override-module"
            );
            if ($rcLib !== 0) {
                \Manticore\dprint("compile: clang -c (library) failed (rc=" . (string)$rcLib . "); IR at " . $llPath);
                return 75;
            }
            if (!$keep) {
                \Manticore\system("rm -f " . $llPath);
            }
            return 0;
        }

        // clang understands `-x ir` for plain LLVM textual IR. cc on both
        // Linux and macOS picks the system linker plus libc by default.
        // `-ffunction-sections` puts each function in its own section so the
        // link-time dead-strip below drops every unreferenced stdlib function
        // (a hello-world no longer drags in all of Json/Libc/stdlib).
        // Errors on stderr already, but surface our own rc too.
        $objs = \Manticore\assemble_ir($ir, $base, "-ffunction-sections -fdata-sections");
        if ($objs === []) {
            return 75;
        }
        if ($keep) {
            \Manticore\dprint("compile: kept IR " . $base . ".*.ll");
        }
        $flagsT = \Compile\Stats::begin('link flags');
        $objList = \implode(" ", $objs);
        // Link the prebuilt stdlib.o only when the program imported a bundled
        // stdlib function (str_starts_with / ctype_* / file_*). A self-contained
        // program (e.g. the compiler's own source, which defines the stdlib)
        // links without it — avoids duplicate symbols.
        $linkExtra = "";
        // Native libraries this module's own `#[Ffi\Library]` bindings named.
        $libs = \Manticore\CompileArgs::$ffiLibs;
        $weak = \Manticore\CompileArgs::$weakSyms;
        if (\Manticore\CompileArgs::$linkStdlib) {
            $stdlibObj = \Manticore\find_stdlib_object();
            if ($stdlibObj !== "") {
                $linkExtra = " " . \escapeshellarg($stdlibObj);
            } else {
                \Manticore\dprint("compile: program uses bundled stdlib but stdlib.o not found — link may fail");
            }
            // The bundled stdlib's own bindings — its preg_* wrappers reference
            // libpcre2-8, its TLS transport libssl/libcrypto, its iconv_* wrappers
            // libiconv (on Darwin; glibc has it inside libc), its scheduler
            // signalfd — none of which this module names. They ride in the stdlib's
            // `.sig`, since the wrapper that calls them is emitted over there.
            // Dead-strip + --as-needed drop whichever the program never reaches.
            foreach (
                \Manticore\stdlib_sig_list(
                    "libs",
                    ["pcre2-8", "ssl", "crypto", "iconv"]
                ) as $l
            ) {
                $libs[] = $l;
            }
            foreach (
                \Manticore\stdlib_sig_list(
                    "weak",
                    [
                        "__errno_location",
                        "epoll_create1",
                        "epoll_ctl",
                        "epoll_wait",
                        "signalfd",
                    ]
                ) as $w
            ) {
                $weak[] = $w;
            }
        }
        $preLib = $linkExtra;
        $libFlags = \Manticore\ffi_link_flags($libs);
        if ($libFlags !== "") {
            $linkExtra .= $libFlags;
        }
        // Dead-strip unreferenced functions at link time — the prebuilt stdlib.o
        // is one object (linked wholesale), so without this a tiny program carries
        // the entire stdlib (~75 KB hello-world). macOS ld64 strips at the
        // symbol/atom level (`-dead_strip`); GNU/lld need section GC (`--gc-sections`,
        // paired with the `-ffunction-sections` above). `-dead_strip_dylibs` /
        // `--as-needed` drop a linked-but-unreferenced dylib (e.g. libpcre2 in a
        // program that uses the stdlib but no preg_*).
        //
        // Every extern_weak the module emitted is a weak-undefined ld64 rejects
        // unless `-U <sym>` permits it: errno's per-host accessor (__mc_errno
        // declares BOTH __error and __errno_location, null-tests, and calls
        // whichever is present), plus Io\Poll's epoll backend and the scheduler's
        // signalfd, which bind Linux-only symbols `#[Ffi\Weak]`. Each binds to 0 on
        // the host that lacks it and the guarded branch never calls it.
        //
        // The set is DERIVED — it used to be a hand-written list sitting beside the
        // bindings it duplicated, free to drift the moment someone added a weak one.
        // Demand-gating falls out of that: a program that pulls in no weak binding
        // now gets no -U flags at all.
        //
        // GNU ld auto-binds weak-undefined to 0, so Linux needs none of this.
        // -lm: libm is folded into libSystem on Darwin (auto-linked) but is a
        // separate archive on glibc/musl — a program calling tanh/sinh/pow/fmod
        // (non-intrinsic libm fns the compiler lowers to plain calls) links with an
        // undefined reference without it. `--as-needed` drops it when unreferenced.
        //
        // `--as-needed` is POSITIONAL: it governs the libraries after it. Placed at
        // the tail it covered -lm alone, so on Debian every library reached the
        // binary, while Alpine's and Ubuntu's gcc switch it on at the head — two
        // different links from one command. It leads the line now, on every Linux.
        $gc = \Manticore\is_darwin()
            ? " -Wl,-dead_strip -Wl,-dead_strip_dylibs" . \Manticore\weak_undef_flags($weak) . \Manticore\darwin_export_flags()
            : " -Wl,--gc-sections -lm";
        $gc = $gc . \Manticore\debug_link_flags() . \Manticore\pgo_link_flags();
        $asNeeded = \Manticore\is_darwin() ? "" : " -Wl,--as-needed";
        \Compile\Stats::step('link flags', $flagsT, -1, -1);
        $linkT = \Compile\Stats::begin('link');
        $rc2 = \Manticore\system("cc" . $asNeeded . " " . $objList . $linkExtra . $gc . " -o " . $output);
        // Cached library flags may predate a change on the host: probe again, once.
        if ($rc2 !== 0 && \Manticore\link_flags_forget()) {
            // Probed directly: a cache entry that could not be removed would hand back the same flags.
            $linkExtra = $preLib . \Manticore\ffi_link_flags_probe($libs);
            $rc2 = \Manticore\system("cc" . $asNeeded . " " . $objList . $linkExtra . $gc . " -o " . $output);
        }
        \Compile\Stats::step('link', $linkT, -1, -1);
        if ($rc2 !== 0) {
            \Manticore\dprint("compile: cc link failed (rc=" . (string)$rc2 . "); objects at " . $objList);
            return 76;
        }
        // Linked: the staged IR and objects have no further use. Kept under
        // --keep-ir, which is the escape hatch for reading what was emitted.
        if (!$keep) {
            \Manticore\system("rm -f " . $llPath . " " . $objPath . " " . $objList . " " . $base . ".p*.ll " . $base . ".s*.ll");
        }
        return 0;
    }

    /** Set the native backend up for `--os` / `--arch` (default: this host), `-g`, `-j` and the NBE_OFF passes; 0, or the exit code. */
    public static function nativeTarget(): int
    {
        $nbeOff = \getenv('NBE_OFF');
        if (\is_string($nbeOff) && $nbeOff !== '') {
            foreach (\explode(',', $nbeOff) as $pass) {
                \Compile\Native\Optimize::$off[$pass] = true;
                \Compile\Native\Arm64\Isel::$noLeaf = $pass === 'leaf' || \Compile\Native\Arm64\Isel::$noLeaf;
                \Compile\Native\X64\Isel::$noLeaf = \Compile\Native\Arm64\Isel::$noLeaf;
            }
        }
        $os = \Manticore\CompileArgs::$targetOs === '' ? \strtolower(\Manticore\target_os_family()) : \Manticore\CompileArgs::$targetOs;
        if ($os !== 'linux' && $os !== 'darwin') {
            \Manticore\dprint('compile: --os must be linux or darwin');
            return 64;
        }
        $arch = \Manticore\CompileArgs::$targetArch === '' ? \Manticore\host_arch() : \Manticore\CompileArgs::$targetArch;
        if ($arch !== 'arm64' && $arch !== 'x86_64') {
            \Manticore\dprint('compile: --arch must be arm64 or x86_64');
            return 64;
        }
        \Compile\Native\Target::linux($os === 'linux');
        \Compile\Native\Target::x64($arch === 'x86_64');
        \Compile\Native\Debug::$full = \Manticore\CompileArgs::$debugInfo;
        \Compile\Native\Program::$jobs = \Manticore\CompileArgs::$jobs === 0 ? \Manticore\host_jobs() : \Manticore\CompileArgs::$jobs;
        return 0;
    }

    /** Why the last {@see runNativeLibrary} refused the library (exit code 65), '' when it is an error of the source itself. */
    public static string $refusal = '';

    /**
     * A library with the native backend: `$output` (its own functions; docs/design/native/libraries.md) and `$output.sig`.
     * The pair is replaced only once both are written.
     *
     * @param string[] $sources
     * @param string[] $paths
     * @param string[] $uses the objects of the libraries it uses
     */
    public static function runNativeLibrary(array $sources, array $paths, string $output, bool $noCache, array $uses = []): int
    {
        \Compile\Native\NativeLib::$nested = [];
        $externs = \Manticore\CompileArgs::$externDecls;
        do {
            \Compile\Native\NativeLib::$again = false;
            \Manticore\CompileArgs::$externDecls = $externs;
            $rc = self::tryNativeLibrary($sources, $paths, $output, $noCache, $uses);
            // (the front end found declarations inside blocks: once more, publishing them)
        } while (\Compile\Native\NativeLib::$again);
        return $rc;
    }

    /**
     * @param string[] $sources
     * @param string[] $paths
     * @param string[] $uses
     */
    private static function tryNativeLibrary(array $sources, array $paths, string $output, bool $noCache, array $uses): int
    {
        self::$refusal = '';
        \Compile\Native\PartCache::$on = !$noCache && \getenv('NBE_CACHE') !== '0';
        $rc = self::nativeTarget();
        if ($rc !== 0) {
            return $rc;
        }
        \Manticore\CompileArgs::$emitLibrary = true;
        if (!\Manticore\import_stdlib_decls(false, false)) {
            return 65;
        }
        \Compile\Native\NativeLib::reset();
        \Compile\Native\NativeLib::$building = true;
        foreach ($uses as $lib) {
            $json = (string)\Manticore\read_file($lib . '.sig');
            $why = $json === '' ? 'no ' . $lib . '.sig: build that library first' : \Compile\Native\NativeLib::using($json, $lib);
            if ($why !== '') {
                self::$refusal = $why;
                return 65;
            }
            foreach (\Manticore\Sig::declsFromJson($json) as $d) {
                \Manticore\CompileArgs::$externDecls[] = $d;
            }
            foreach (\Manticore\Sig::constantsFromJson($json) as $cn => $cv) {
                \Manticore\CompileArgs::$externConstants[$cn] = $cv;
            }
        }
        $theirs = \Compile\Native\NativeLib::declarations();
        $theirFiles = \Compile\Native\NativeLib::files();
        foreach ((new \Compile\Mir\PreludeDemand($sources))->called() as $n) {
            if (!\str_contains($n, '\\')) {
                \Compile\Native\NativeLib::$calls[$n] = true;
            }
        }
        try {
            $read = new \Compile\Native\LibSource($sources, $paths, \Compile\Native\NativeLib::$nested);
            $world = \Compile\Native\NativeLib::classes($read);
            $sources = $read->sources;
        } catch (\RuntimeException $e) {
            self::$refusal = $e->getMessage();
            \Compile\Native\NativeLib::reset();
            \Manticore\CompileArgs::$emitLibrary = false;
            return 65;
        }
        if ($world !== '') {
            \array_unshift($sources, $world);
            \array_unshift($paths, '');
        }
        $sources = [...$theirs, ...$sources];
        $paths = [...$theirFiles, ...$paths];
        $rc = self::nativeLibrary($sources, $paths, $output);
        \Compile\Native\NativeLib::reset();
        \Manticore\CompileArgs::$emitLibrary = false;
        return $rc;
    }

    /**
     * @param string[] $sources
     * @param string[] $paths
     */
    private static function nativeLibrary(array $sources, array $paths, string $output): int
    {
        try {
            $module = \Compile\Native\StdlibSource::frontEnd($sources, $paths);
            if ($module === null) {
                if (!\Compile\Native\NativeLib::$again) {
                    \Manticore\dprint('compile: front-end (parse/typeck/IR) returned null (rc=65)');
                }
                return 65;
            }
            /** @var array<string, bool> $libs */
            $libs = [];
            /** @var array<string, bool> $weak */
            $weak = [];
            foreach ($module->functions as $fn) {
                if ($fn->ffiSymbol === null || $fn->isPrelude || \Compile\Native\NativeLib::internal($fn->name)) {
                    continue;
                }
                \Compile\Native\PrebuiltStdlib::$bindings[$fn->ffiSymbol] = ($fn->ffiWeak ? '!' : '') . ($fn->ffiLibrary === 'c' ? '' : $fn->ffiLibrary);
                if ($fn->ffiLibrary !== '' && $fn->ffiLibrary !== 'c') {
                    $libs[$fn->ffiLibrary] = true;
                }
                if ($fn->ffiWeak) {
                    $weak[$fn->ffiSymbol] = true;
                }
            }
            // (before the backend: it erases the module as it goes)
            \Compile\Native\NativeLib::declare($module);
            $sig = \Manticore\Sig::emitModule($module, \array_keys($libs), \array_keys($weak));
            $asm = \Manticore\CompileArgs::$emitAsm;
            \Compile\Native\Program::$keepInsts = $asm;
            \Compile\Native\Program::$objects = false;
            \Compile\Native\CrashTrace::$on = false;
            \Compile\Native\Debug::$machoDwarf = !\Compile\Native\PrebuiltStdlib::$building;
            $prog = \Compile\Native\Program::build($module);
            $text = $prog->text ?? \Compile\Native\Text::encode($prog->functions);
            \Compile\Native\CrashTrace::finish($prog, $text, !$asm || !\Compile\Native\Target::$x64);
            $sig = \substr($sig, 0, (int)\strrpos($sig, '}')) . \Compile\Native\NativeLib::sigKeys() . "}\n";
            if ($asm) {
                return \Manticore\write_file($output, \Compile\Native\Target::asm($prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs)) ? 0 : 73;
            }
            $tmp = $output . '.new';
            if (\Compile\Native\Target::$linux) {
                \Compile\Native\Elf\ObjectWriter::writeObject($tmp, $prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs, $prog->debug, $text, false, $prog->exported, \Compile\Native\PrebuiltStdlib::$building);
            } else {
                \Compile\Native\MachO\ObjectWriter::writeObject($tmp, $prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs, $prog->debug, $text, false, $prog->exported);
            }
            \Compile\Native\Program::finish();
            if (!\Manticore\write_file($tmp . '.sig', $sig)) {
                @\unlink($tmp);
                @\unlink($tmp . '.sig');
                \Manticore\dprint('compile: cannot write ' . $tmp . '.sig (rc=73)');
                return 73;
            }
            // the old interface goes first: whatever stops this half-way leaves no `.sig` beside another build's object
            if (\file_exists($output . '.sig')) {
                @\unlink($output . '.sig');
            }
            if (!\rename($tmp, $output) || !\rename($tmp . '.sig', $output . '.sig')) {
                \Manticore\dprint('compile: cannot write ' . $output . ' (rc=73)');
                return 73;
            }
            return 0;
        } catch (\RuntimeException $e) {
            self::$refusal = $e->getMessage();
            if (\getenv('MANTICORE_FE_TRACE') === '1') {
                \Manticore\dprint($e->getTraceAsString());
            }
            return 65;
        } catch (\LogicException | \Error $e) {
            \Manticore\dprint('compile: internal compiler error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return 70;
        }
    }
    /**
     * `--backend=native`: MIR -> LIR -> linear scan -> arm64 / x86_64 -> Mach-O / ELF .o, no LLVM.
     * A Lower rejection is an error, never a fallback to LLVM. Also a manifest application's ({@see BuildCommand}),
     * with its extensions' link flags in `$linkFlags`.
     *
     * @param string[] $sources
     * @param string[] $paths
     */
    public static function runNative(array $sources, array $paths, string $output, bool $noCache, string $linkFlags = ''): int
    {
        \Compile\Native\PartCache::$on = !$noCache && \getenv('NBE_CACHE') !== '0';
        // (with a prebuilt stdlib {@see \Compile\Native\StdlibSource::frontEnd} makes them: which ones, its demand says)
        $adapters = \Compile\Native\PrebuiltStdlib::path() !== '' ? '' : \Compile\Native\NativeLib::adapters();
        if ($adapters !== '') {
            \array_unshift($sources, $adapters);
            \array_unshift($paths, '');
        }
        $sources = [...\Compile\Native\NativeLib::declarations(), ...$sources];
        $paths = [...\Compile\Native\NativeLib::files(), ...$paths];
        $rc = self::nativeTarget();
        if ($rc !== 0) {
            return $rc;
        }
        try {
            \Compile\Native\PrebuiltStdlib::open();
        } catch (\RuntimeException $e) {
            \Manticore\dprint('compile: ' . $e->getMessage());
            return 65;
        }
        $module = \Compile\Native\StdlibSource::frontEnd($sources, $paths);
        if ($module === null) {
            \Manticore\dprint("compile: front-end (parse/typeck/IR) returned null (rc=65)");
            return 65;
        }
        $asm = \Manticore\CompileArgs::$emitAsm;
        $hostArch = \Manticore\host_arch();
        $os = \Compile\Native\Target::$linux ? 'linux' : 'darwin';
        $arch = \Compile\Native\Target::$x64 ? 'x86_64' : 'arm64';
        \Compile\Native\CrashTrace::$on = true;
        // Darwin links either arch (`cc -arch`, Rosetta runs x86_64); a foreign arch on Linux only writes the object
        $cross = $os !== \strtolower(\Manticore\target_os_family()) || ($os === 'linux' && $arch !== $hostArch);
        $objPath = $cross ? $output : $output . ($asm ? '.native.s' : '.native.o');
        // macOS DWARF stays in the object: worth writing only when the object outlives the link
        \Compile\Native\Debug::$machoDwarf = $cross || \Manticore\CompileArgs::$debugInfo || \Manticore\CompileArgs::$keepIr;
        try {
            $t = \Compile\Stats::begin('native backend');
            // the assembly text writer reads `Inst`s; the object writers the text streamed during selection
            \Compile\Native\Program::$keepInsts = $asm;
            // one object per lowering chunk plus the program object (docs/design/native/object-chunks.md); a cross build
            // writes them beside its output, `<out>.c<n>.o`, named in `<out>.ldflags`
            \Compile\Native\Program::$objects = !$asm && \getenv('NBE_OBJ_CHUNKS') !== '0';
            \Compile\Native\Program::$objPrefix = ($cross ? $output : $objPath) . '.c';
            // (--keep-ir: kept beside the object, cached ones copied)
            \Compile\Native\Program::$objCopy = $cross || \Manticore\CompileArgs::$keepIr;
            $prog = \Compile\Native\Program::build($module);
            \Compile\Stats::step('native backend', $t, $prog->text !== null ? \count($prog->text->off) : \count($prog->functions), $prog->instCount);
            $t = \Compile\Stats::begin('native emit');
            $text = $prog->text ?? \Compile\Native\Text::encode($prog->functions);
            if (\Compile\Stats::reporting()) {
                $marks = 0;
                foreach ($text->markOff as $m) {
                    $marks += \count($m);
                }
                \Compile\Stats::line('native text encoded: ' . (string)\intdiv(\strlen($text->bytes), 1 << 20) . ' MB, '
                    . (string)\count($text->relocAt) . ' relocs, ' . (string)$marks . ' marks');
            }
            // the crash table's line rows need code offsets: exact for our objects and arm64 text, not for x86_64
            // text (the assembler relaxes branches), which keeps function granularity
            \Compile\Native\CrashTrace::finish($prog, $prog->index ?? $text, !$asm || !\Compile\Native\Target::$x64);
            if ($asm) {
                if (!\Manticore\write_file($objPath, \Compile\Native\Target::asm($prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs))) {
                    \Manticore\dprint('compile: cannot write ' . $objPath . ' (rc=73)');
                    return 73;
                }
            } else {
                if (\Compile\Native\Target::$linux) {
                    \Compile\Native\Elf\ObjectWriter::writeObject($objPath, $prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs, $prog->debug, $text, $prog->shared);
                } else {
                    \Compile\Native\MachO\ObjectWriter::writeObject($objPath, $prog->functions, $prog->data, $prog->bss, $prog->ptrData, $prog->rwData, $prog->relocs, $prog->debug, $text, $prog->shared);
                }
            }
            \Compile\Stats::step('native emit', $t, -1, -1);
        } catch (\RuntimeException $e) {
            \Manticore\dprint('compile: native backend: ' . $e->getMessage() . (\getenv('MANTICORE_FE_TRACE') === '1' ? "\n" . $e->getTraceAsString() : ''));
            return 65;
        } catch (\LogicException $e) {
            // an invariant of the backend itself broke (Isel / encoder / runtime generator), not a refusal of the program
            \Manticore\dprint('compile: internal compiler error: ' . $e->getMessage());
            return 70;
        } catch (\Error $e) {
            // a crash of the backend's own code (a null read, an unhandled match): where, not just what
            \Manticore\dprint('compile: internal compiler error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return 70;
        }
        foreach (\Compile\Native\NativeLib::$libs as $l) {
            if (!\in_array($l, $prog->libs, true)) {
                $prog->libs[] = $l;
            }
        }
        $prog->weak = \array_merge($prog->weak, \Compile\Native\NativeLib::$weak);
        if ($cross) {
            \Compile\Native\Program::finish();
            // the link happens elsewhere: the chunk objects (by name, linked from the output's directory) and the
            // libraries it needs ride beside the object
            $ld = '';
            foreach ($prog->objectPaths as $o) {
                $ld .= \basename($o) . "\n";
            }
            foreach (\Compile\Native\NativeLib::$objects as $o) {
                $ld .= \realpath($o) . "\n";
            }
            foreach ($prog->libs as $l) {
                $ld .= '-l' . $l . "\n";
            }
            if ($ld !== '' && !\Manticore\write_file($output . '.ldflags', $ld)) {
                \Manticore\dprint('compile: cannot write ' . $output . '.ldflags (rc=73)');
                return 73;
            }
            return 0;
        }
        $t = \Compile\Stats::begin('link');
        $strip = \Manticore\CompileArgs::$strip ? ' -Wl,-S -Wl,-x' : '';
        // the host's probed library paths are its own arch's: a foreign arch (Rosetta) links the SDK's by name
        $libFlags = $prog->libs === [] ? '' : ($arch !== $hostArch ? ' -l' . \implode(' -l', $prog->libs) : \Manticore\ffi_link_flags($prog->libs));
        if ($os === 'darwin') {
            $libFlags .= \Manticore\weak_undef_flags($prog->weak);
        }
        $objs = '';
        if (\in_array(\Compile\Native\PrebuiltStdlib::path(), \Compile\Native\NativeLib::$objects, true)) {
            // (the functions of the stdlib's object nothing calls name adapters this program does not have)
            $linkFlags .= $os === 'darwin' ? ' -Wl,-dead_strip' : ' -Wl,--gc-sections';
        }
        foreach (\Compile\Native\NativeLib::$objects as $o) {
            $linkFlags .= ' ' . \escapeshellarg($o);
        }
        foreach ($prog->objectPaths as $o) {
            $objs .= ' ' . \escapeshellarg($o);
        }
        $objList = '';
        if (\strlen($objs) > 100000) {
            // thousands of chunk objects overflow ARG_MAX (execve fails, sh answers 127): hand them over in a list file
            $objList = $objPath . '.objs';
            $lines = '';
            foreach ($prog->objectPaths as $o) {
                $lines .= ($os === 'darwin' ? $o : \escapeshellarg($o)) . "\n";
            }
            if (!\Manticore\write_file($objList, $lines)) {
                \Manticore\dprint('compile: cannot write ' . $objList . ' (rc=73)');
                return 73;
            }
            $objs = $os === 'darwin' ? ' -Wl,-filelist,' . \escapeshellarg($objList) : ' @' . \escapeshellarg($objList);
        }
        // several objects on Linux: lld links them in parallel when it is there
        $lld = $prog->objectPaths !== [] && $os === 'linux' && \Manticore\system('command -v ld.lld >/dev/null 2>&1') === 0 ? ' -fuse-ld=lld' : '';
        $lc = 'cc ' . ($arch !== $hostArch ? '-arch ' . $arch . ' ' : '') . $objPath . $objs . $libFlags . ($linkFlags === '' ? '' : ' ' . $linkFlags) . (\Compile\Native\Program::$check && $os === 'darwin' ? ' -Wl,-no_compact_unwind' : '') . $lld . ' -o ' . $output . $strip;
        $rc = \Manticore\system($lc);
        \Compile\Stats::step('link', $t, -1, -1);
        if ($objList !== '') {
            @\unlink($objList);
        }
        \Compile\Native\Program::finish();
        // macOS keeps DWARF in the object (the binary's debug map points at it): -g copies it into <out>.dSYM
        if ($rc === 0 && $os === 'darwin' && \Manticore\CompileArgs::$debugInfo && !\Manticore\CompileArgs::$strip && !$asm) {
            $t = \Compile\Stats::begin('dsymutil');
            \Manticore\system('dsymutil ' . $output);
            \Compile\Stats::step('dsymutil', $t, -1, -1);
        }
        if (\Manticore\CompileArgs::$keepIr) {
            \Manticore\dprint('compile: kept ' . ($asm ? 'assembly ' : 'object ') . $objPath);
        } else {
            \Manticore\system('rm -f ' . $objPath);
            foreach ($prog->objectPaths as $o) {
                // (a cached chunk object stays in the cache)
                if (\str_starts_with($o, $objPath . '.c')) {
                    @\unlink($o);
                }
            }
        }
        if ($rc !== 0) {
            \Manticore\dprint("compile: cc link failed (rc=" . (string)$rc . ")");
            return 76;
        }
        return 0;
    }
}
