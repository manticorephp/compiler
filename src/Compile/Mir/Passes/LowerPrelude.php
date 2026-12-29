<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\BitOp;
use Compile\Mir\BitNot_;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayElement_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Spread_;
use Compile\Mir\Block;
use Compile\Mir\ClassDef;
use Compile\Mir\EnumDef;
use Compile\Mir\BoolConst;
use Compile\Mir\Break_;
use Compile\Mir\Call;
use Compile\Mir\Walk;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Continue_;
use Compile\Mir\Goto_;
use Compile\Mir\Label_;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
use Compile\Mir\FloatConst;
use Compile\Mir\FunctionDef;
use Compile\Mir\Foreach_;
use Compile\Mir\For_;
use Compile\Mir\DoWhile_;
use Compile\Mir\IncDec;
use Compile\Mir\StaticProp_;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\Isset_;
use Compile\Mir\Unset_;
use Compile\Mir\ClassName_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RefBind_;
use Compile\Mir\RefAddr_;
use Compile\Mir\Throw_;
use Compile\Mir\Yield_;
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
use Compile\Mir\MethodCall_;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\NullConst;
use Compile\Mir\Param;
use Compile\Mir\Pass;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\StringConst;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;
use Parser\Ast\Program;

/**
 * The synthesized prelude: PHP source the compiler builds for itself
 * (Throwable, the array classes, predefined constants, the CLI superglobals).
 *
 * A trait on the one {@see LowerFromAst} host — split by concern so a reader opens
 * the file for the thing they are looking at. State stays on the host.
 */
trait LowerPrelude
{
    /**
     * The prelude as PHP source, assembled from `prelude/*.php` and parsed once.
     *
     * Nothing here is a string literal in the compiler any more: the Throwable
     * hierarchy, the backtrace-frame builder, var_dump's recursive backend, the
     * SPL array classes, the array functions, the CLI superglobals and print_r
     * are ordinary PHP files, read by Main (see {@see \Manticore\find_prelude_src})
     * and gated by what the program actually demands ({@see \Compile\Mir\PreludeDemand}).
     *
     * `exceptions.php` is unconditional — every program can `throw`. It calls
     * `__mir_bt_frames`, which arrives from `backtrace.php` (a program that
     * queries a trace) or `backtrace_stub.php` (one that does not); Main picks
     * one, so the name is always defined exactly once.
     *
     * The one thing still GENERATED is `__mir_dump_object` — it is written from
     * the finished class table, so it cannot be a file. See {@see dumpObjectSrc}.
     *
     * @return \Parser\Ast\Stmt[]
     */
    private function preludeStatements(): array
    {
        // Each prelude file is parsed ON ITS OWN and the statements are joined in
        // this order (classes are still built in source order). Parsed as one
        // concatenated blob, a function's line numbers were its offset in the
        // blob, so they moved with whichever files a program injected — the same
        // prelude function compiled to different text in different programs.
        /** @var string[] */
        $parts = [];
        $parts[] = $this->exceptionsSrc;
        $parts[] = $this->resourceSrc;
        $parts[] = $this->fiberSrc;
        $parts[] = $this->backtraceSrc;
        if ($this->includeVarDump) {
            $parts[] = $this->varDumpSrc;
        }
        if ($this->includeArrayClasses) {
            $parts[] = $this->arrayClassesSrc;
        }
        if ($this->splIteratorsSrc !== '') {
            // After spl_arrays.php: AppendIterator hands out an ArrayIterator.
            $parts[] = $this->splIteratorsSrc;
        }
        if ($this->includeCli) {
            $parts[] = $this->cliSrc;
        }
        if ($this->includeVarExport) {
            $parts[] = $this->varExportSrc;
        }
        if ($this->includePrintR) {
            $parts[] = $this->printRSrc;
        }
        if ($this->includeSerialize) {
            $parts[] = $this->serializeSrc;
        }
        if ($this->includeUnserialize) {
            $parts[] = $this->unserializeSrc;
        }
        if ($this->includeReflection) {
            // After exceptions.php: ReflectionException extends Exception, and
            // the sources are concatenated then parsed as one unit.
            $parts[] = $this->reflectionSrc;
        }
        if ($this->includeAttributes) {
            // Depends on nothing (and nothing depends on it) — placed beside
            // reflection because that is what gates it.
            $parts[] = $this->attributesSrc;
        }
        if ($this->includeDateTime) {
            // After exceptions.php (DateMalformedStringException extends
            // Exception, DateError extends Error) and after spl_arrays.php,
            // whose interfaces DatePeriod implements.
            $parts[] = $this->dateTimeSrc;
        }
        if ($this->sortDirectionSrc !== '') {
            $parts[] = $this->sortDirectionSrc;
        }
        if ($this->binarySrc !== '') {
            $parts[] = $this->binarySrc;
        }
        if ($this->errorsSrc !== '') {
            // After exceptions.php — __mc_dispatch_uncaught takes a Throwable.
            $parts[] = $this->errorsSrc;
        }
        if ($this->obSrc !== '') {
            // After errors.php: both are drained from the same atexit family,
            // and __mc_ob_shutdown must run after the shutdown queue it may be
            // buffering the output of.
            $parts[] = $this->obSrc;
        }
        if ($this->filterFnsSrc !== '') {
            // Calls the stdlib validators and throws Filter\ (parsed after this blob).
            $parts[] = $this->filterFnsSrc;
        }
        if ($this->autoloadSrc !== '') {
            // Order-independent — the queue holds callables and calls nothing
            // else in the prelude.
            $parts[] = $this->autoloadSrc;
        }
        if ($this->sapiSrc !== '') {
            // After exceptions.php (setcookie throws ValueError) and after
            // cli.php, which Main forces on: the request context seeds $_SERVER.
            $parts[] = $this->sapiSrc;
        }
        if ($this->sessionSrc !== '') {
            // LAST: it names Manticore\Sapi\Context (sapi.php), __McUnSt (unserialize.php) and
            // the Throwable hierarchy, and Main forces every one of those on.
            $parts[] = $this->sessionSrc;
        }
        if ($this->xmlSrc !== '') {
            // ext/simplexml — global namespace, so it belongs to this blob and
            // not to the braced tier below. After exceptions.php: the
            // SimpleXMLElement constructor throws on malformed input.
            //
            // ⚠ ORDER IS LOAD-BEARING. Classes are built in SOURCE order, so a
            // subclass parsed ahead of its parent inherits ZERO slots and its
            // objects walk off their own layout: xml.php defines
            // SimpleXMLElement before SimpleXMLIterator extends it, and
            // xml_dom.php defines DOMNode before every DOM subclass.
            $parts[] = $this->xmlSrc;
            $parts[] = $this->xmlXpathSrc;
            $parts[] = $this->xmlDomSrc;
        }
        if ($this->curlSrc !== '') {
            // ext/curl — global namespace, so it rides this blob too. After
            // exceptions.php (curl_setopt throws ValueError/TypeError and
            // curl_exec rethrows a callback's Throwable) and after resource.php
            // (CURLOPT_FILE / INFILE / STDERR take a \Resource).
            //
            // ⚠ ORDER IS LOAD-BEARING, same rule as xml above: curl_multi.php
            // names __McCurl and CurlHandle, both defined in curl.php.
            $parts[] = $this->curlSrc;
            $parts[] = $this->curlMultiSrc;
        }
        if ($this->pdoSrc !== '') {
            // ext/pdo — global namespace, so it rides this blob. After
            // exceptions.php (PDOException extends RuntimeException) and after
            // spl_arrays.php, whose IteratorAggregate/Iterator PDOStatement and
            // its row iterator implement.
            //
            // ⚠ ORDER IS LOAD-BEARING, same rule as xml and curl above:
            // pdo_sqlite.php implements the __McPdoDrv / __McPdoDrvStmt
            // interfaces pdo.php declares, and a class built before the
            // interface it implements inherits nothing.
            $parts[] = $this->pdoSrc;
            $parts[] = $this->pdoSqliteSrc;
            $parts[] = $this->pdoSqlSrc;
            $parts[] = $this->pdoPgsqlSrc;
            $parts[] = $this->pdoMysqlSrc;
        }
        if ($this->mysqliSrc !== '') {
            // After exceptions.php and spl_arrays.php (RuntimeException, IteratorAggregate).
            $parts[] = $this->mysqliSrc;
        }
        if ($this->tokenizerSrc !== '') {
            // ext/tokenizer. Core BEFORE api — classes are built in source order
            // and token_get_all() constructs __McTok.
            $parts[] = $this->tokenizerSrc;
            $parts[] = $this->tokenizerApiSrc;
        }
        if ($this->opensslSrc !== '') {
            // ext/openssl certificate reading. Self-contained: DER in, arrays out,
            // no dependency on any other prelude fragment.
            $parts[] = $this->opensslSrc;
        }
        if ($this->intlSrc !== '') {
            // ext/intl. After exceptions.php (ValueError).
            $parts[] = $this->intlSrc;
        }
        if ($this->weakSrc !== '') {
            // WeakMap / WeakReference. After spl_arrays.php: WeakMap implements
            // ArrayAccess, Countable and IteratorAggregate.
            $parts[] = $this->weakSrc;
        }
        if ($this->streamErrorsSrc !== '') {
            $parts[] = $this->streamErrorsSrc;
        }
        // The array functions come last, because the prelude calls them too
        // (`SplQueue` slices its list, `SplDoublyLinkedList::add` splices):
        // the program's own demand decided the two flags, and a prelude file
        // that is in counts like the program. Without this its call compiled
        // to an undefined-function trap in any program that did not happen to
        // call the same function itself.
        if (!$this->includeArrayFns || !$this->includeArrayFnsExt) {
            $own = new \Compile\Mir\PreludeDemand([
                "<?php\n" . \implode('', $parts), "<?php\n" . $this->ioPollSrc, "<?php\n" . $this->pcntlSrc,
                "<?php\n" . $this->asyncSrc, "<?php\n" . $this->bufferSrc, "<?php\n" . $this->httpSrc,
                "<?php\n" . $this->wsSrc, "<?php\n" . $this->dsSrc, "<?php\n" . $this->randomSrc,
                "<?php\n" . $this->bcmathSrc, "<?php\n" . $this->overloadSrc,
                "<?php\n" . $this->wsSrc, "<?php\n" . $this->dsSrc, "<?php\n" . $this->filterSrc, "<?php\n" . $this->timeSrc, "<?php\n" . $this->opensslClassesSrc,
            ]);
            if (!$this->includeArrayFnsExt
                && $own->callsAny(\Compile\Mir\PreludeDemand::definedFunctions($this->arrayFnsExtSrc))) {
                $this->includeArrayFnsExt = true;
            }
            if (!$this->includeArrayFns) {
                $base = \Compile\Mir\PreludeDemand::definedFunctions($this->arrayFnsSrc);
                if ($own->callsAny($base) || ($this->includeArrayFnsExt
                        && (new \Compile\Mir\PreludeDemand(["<?php\n" . $this->arrayFnsExtSrc]))->callsAny($base))) {
                    $this->includeArrayFns = true;
                }
            }
        }
        if ($this->includeArrayFns) {
            $parts[] = $this->arrayFnsSrc;
        }
        if ($this->includeArrayFnsExt) {
            $parts[] = $this->arrayFnsExtSrc;
        }
        // A file that does not open with `<?php` is still CODE: the tag is added,
        // never assumed. (Headerless fragments are decided upstream, by
        // PreludeDemand::definedFunctions, which chooses whether they are injected.)
        /** @var \Parser\Ast\Stmt[] */
        $stmts = [];
        foreach ($parts as $part) {
            if ($part === '') { continue; }
            $code = \str_starts_with($part, '<?php') ? $part : "<?php\n" . $part;
            foreach (\Parser\Parser::parseSource($code)->statements as $s) { $stmts[] = $s; }
        }
        // Io\Poll is a NAMESPACED class tree (braced `namespace Io\Poll {}`).
        // PHP forbids mixing bracketed + unbracketed namespaces in one unit, so
        // it is parsed on its OWN (all-braced, self-contained) and its statements
        // are appended — the namespaces resolve to their real FQNs that way.
        if ($this->ioPollSrc !== '') {
            $ip = \Parser\Parser::parseSource("<?php\n" . $this->ioPollSrc);
            foreach ($ip->statements as $s) { $stmts[] = $s; }
        }
        // ext/pcntl — braced namespaces too, and BEFORE async: the scheduler
        // calls pcntl_signal_dispatch().
        if ($this->pcntlSrc !== '') {
            $pc = \Parser\Parser::parseSource("<?php\n" . $this->pcntlSrc);
            foreach ($pc->statements as $s) { $stmts[] = $s; }
        }
        // Async\ — same deal (braced `namespace Async {}`), and AFTER io_poll:
        // the Scheduler holds an \Io\Poll\Context and a \StreamPollHandle.
        if ($this->asyncSrc !== '') {
            $as = \Parser\Parser::parseSource("<?php\n" . $this->asyncSrc);
            foreach ($as->statements as $s) { $stmts[] = $s; }
        }
        // Buffer\ — braced namespace, no dependencies of its own; parsed before
        // Http\, which names Buffer\ByteBuffer in its signatures.
        if ($this->bufferSrc !== '') {
            $bf = \Parser\Parser::parseSource("<?php\n" . $this->bufferSrc);
            foreach ($bf->statements as $s) { $stmts[] = $s; }
        }
        // Http\ — LAST of the braced tier. Its Server rides Async\ (Semaphore,
        // TaskGroup, shutdownOn) and its parser rides Buffer\ByteBuffer, so both
        // must already be registered when its signatures are lowered.
        if ($this->httpSrc !== '') {
            $ht = \Parser\Parser::parseSource("<?php\n" . $this->httpSrc);
            foreach ($ht->statements as $s) { $stmts[] = $s; }
        }
        // Http\WebSocket — after Http\: it calls Http\headEnd/splitHead and
        // Http\Response::takeover, and names Http\Request in its signatures.
        if ($this->wsSrc !== '') {
            $ws = \Parser\Parser::parseSource("<?php\n" . $this->wsSrc);
            foreach ($ws->statements as $s) { $stmts[] = $s; }
        }
        // Manticore\Ds — braced namespace, names nothing outside the core.
        if ($this->dsSrc !== '') {
            $ds = \Parser\Parser::parseSource("<?php\n" . $this->dsSrc);
            foreach ($ds->statements as $s) { $stmts[] = $s; }
        }
        // Random\ — braced namespaces, names nothing outside the core.
        if ($this->randomSrc !== '') {
            $rn = \Parser\Parser::parseSource("<?php\n" . $this->randomSrc);
            foreach ($rn->statements as $s) { $stmts[] = $s; }
        }
        // Manticore\Overloadable — braced namespace, an interface only.
        if ($this->overloadSrc !== '') {
            $ov = \Parser\Parser::parseSource("<?php\n" . $this->overloadSrc);
            foreach ($ov->statements as $s) { $stmts[] = $s; }
        }
        // Time\ (PHP 8.6 Duration) — braced namespace.
        if ($this->timeSrc !== '') {
            $tm = \Parser\Parser::parseSource("<?php\n" . $this->timeSrc);
            foreach ($tm->statements as $s) { $stmts[] = $s; }
        }
        // Openssl\ (PHP 8.6 Session / Psk / OpensslException) — braced namespace, extends \Exception only.
        if ($this->opensslClassesSrc !== '') {
            $os = \Parser\Parser::parseSource("<?php\n" . $this->opensslClassesSrc);
            foreach ($os->statements as $s) { $stmts[] = $s; }
        }
        // BcMath\ — braced namespace, calls the stdlib bc* functions only.
        if ($this->bcmathSrc !== '') {
            $bm = \Parser\Parser::parseSource("<?php\n" . $this->bcmathSrc);
            foreach ($bm->statements as $s) { $stmts[] = $s; }
        }
        // Filter\ — braced namespace, extends \Exception only.
        if ($this->filterSrc !== '') {
            $fl = \Parser\Parser::parseSource("<?php\n" . $this->filterSrc);
            foreach ($fl->statements as $s) { $stmts[] = $s; }
        }
        return $stmts;
    }


    /**
     * PHP source for `__mir_obj_to_str` — `(string)` on a value whose STATIC
     * type is a cell but whose runtime tag says object.
     *
     * Why this exists at all: `@__manticore_tagged_to_str` is a single external
     * body in the central core (it is `T` in `lib/manticore_stdlib.o`), so it
     * can never be told what classes a user module holds — and it consequently
     * had no object arm, rendering the tagged word itself. `(string)$sxe['id']`
     * printed `38503727592` where php prints the attribute's text.
     *
     * Generated from the finished class table exactly like {@see dumpObjectSrc}:
     * most-derived first, so a subclass is matched before its base. A class with
     * no `__toString` throws php's Error — also when no class declares one.
     */
    private function objToStrSrc(): string
    {
        $body = '';
        $head = "  switch (__mir_object_class_id(\$v)) {\n";
        $dispatch = "function __mir_obj_to_str(mixed \$v): string {\n" . $head;
        // The same dispatch answering null instead of throwing for a class with no
        // __toString: a cell reaching a string-typed consumer renders a Stringable
        // and keeps its plain pointer strip for any other object.
        $soft = "function __mir_obj_to_str_soft(mixed \$v): ?string {\n" . $head;
        $arm = 0;
        $helperByOwner = [];
        foreach ($this->walkableClassesDerivedFirst(true) as $cname) {
            $owner = $this->methodOwnerClass($cname, "__toString");
            if ($owner === "") { continue; }
            if (isset($helperByOwner[$owner])) {
                $helper = $helperByOwner[$owner];
                $dispatch .= "    case " . (string)$this->classTable[$cname]->classId . ": return " . $helper . "(\$v);\n";
                $soft .= "    case " . (string)$this->classTable[$cname]->classId . ": return " . $helper . "(\$v);\n";
                continue;
            }
            $helper = '__mir_obj_to_str_arm_' . \substr(\sha1($owner), 0, 12);
            $helperByOwner[$owner] = $helper;
            $body .= "function " . $helper . "(mixed \$v): string {\n"
                . "  if (\$v instanceof \\" . $owner . ") { return \$v->__toString(); }\n"
                . "  return '';\n}\n";
            $dispatch .= "    case " . (string)$this->classTable[$cname]->classId . ": return " . $helper . "(\$v);\n";
            $soft .= "    case " . (string)$this->classTable[$cname]->classId . ": return " . $helper . "(\$v);\n";
            $arm = $arm + 1;
        }
        return $body . $soft . "  }\n  return null;\n}\n" . $dispatch . "  }\n"
            . "  throw new \\Error('Object of class ' . \\get_class(\$v) . ' could not be converted to string');\n}\n";
    }

    /**
     * PHP source of the per-class `jsonSerialize()` helpers the class
     * descriptors point at ({@see \Compile\MemoryAbi::DESCRIPTOR_JSON_FN_OFFSET}):
     * one `__mc_jsonser_<id>(mixed): mixed` per class that has the method. A
     * pure function of the class, so every module that emits it agrees.
     */
    private function jsonSerSrc(): string
    {
        $src = '';
        foreach ($this->classTable as $cname => $cd) {
            if ($cname === 'stdClass' || $cd->isStruct || $cd->isAbstract) { continue; }
            if ($this->isTypeDef($cname)) { continue; }
            // A resource is not encodable: JSON_ERROR_UNSUPPORTED_TYPE, and
            // `null` in its place (what JSON_PARTIAL_OUTPUT_ON_ERROR keeps).
            if ($cname === 'Resource') {
                $src .= 'function ' . \Compile\Mir\RuntimeLibrary::jsonSerFn($cd->classId) . "(mixed \$v): mixed {\n"
                    . "  \\__mc_json_err(8);\n  return null;\n}\n";
                continue;
            }
            // DateTime/DateTimeImmutable are not JsonSerializable in php, yet encode as their public state: __mcJson() is that view.
            $jm = $this->declaresMethod($cname, 'jsonSerialize') ? 'jsonSerialize' : ($this->declaresMethod($cname, '__mcJson') ? '__mcJson' : '');
            if ($jm === '') { continue; }
            $src .= 'function ' . \Compile\Mir\RuntimeLibrary::jsonSerFn($cd->classId) . "(mixed \$v): mixed {\n"
                . "  if (\$v instanceof \\" . $cname . ") { return \$v->" . $jm . "(); }\n"
                . "  return null;\n}\n";
        }
        // A backed enum case encodes as its backing value (php's rule). Read
        // off the un-narrowed cell's property view — the one shape that
        // answers it for a case held in a cell.
        foreach ($this->enumTable as $ename => $ed) {
            if ($ed->backing !== 'int' && $ed->backing !== 'string') { continue; }
            $src .= 'function ' . \Compile\Mir\RuntimeLibrary::jsonSerFn($ed->classId) . "(mixed \$v): mixed {\n"
                . "  \$d = (array)\$v;\n  return \$d['value'];\n}\n";
        }
        return $src;
    }

    /**
     * PHP source for `__mir_dump_object` — a class-aware var_dump for typed
     * objects, generated from the complete class table. Each known class gets
     * an `instanceof` branch (most-derived first, so a subclass is matched
     * before its base) that prints `object(Class)#1 (N) { ["prop"]=> ... }` over
     * its declared properties via the recursive `__mir_var_dump`. A dynamic
     * (stdClass / bag) object falls through to a bag walk. Clarity over strict
     * PHP parity: public-style keys (no visibility annotation), a fixed `#1` id.
     */
    private function dumpObjectSrc(): string
    {
        $native = \Manticore\CompileArgs::$backend === 'native';
        $names = $this->walkableClassesDerivedFirst();
        $body = '';
        $sawDebugInfo = false;
        foreach ($this->enumTable as $ename => $_ed) {
            if ($this->declaresMethod($ename, '__debugInfo')) { $sawDebugInfo = true; }
        }
        $enumDebug = !$sawDebugInfo ? '' : "if (method_exists(\$v, '__debugInfo')) {\n"
            . "    \$dd = \$v->__debugInfo();\n"
            . "    echo 'enum(', \$en, ') (', (string)count(\$dd), \") {\\n\";\n"
            . "    __mir_dump_debug_body(\$dd, \$indent);\n"
            . "    echo \$pad, \"}\\n\"; return;\n  } ";
        $closure = <<<'PHP'
function __mir_dump_closure(\Closure $c, int $indent, string $pad): void {
    $d = [];
    $refs = [];
    $p = explode("\x01", __mc_clo_view($c));
    if (count($p) === 6) {
        $d = ['name' => $p[0], 'file' => $p[1], 'line' => (int)$p[2]];
        $static = [];
        $this_ = null;
        if ($p[4] !== '') {
            foreach (explode(',', $p[4]) as $i => $nm) {
                $k = ord($p[5][$i]) - 48;
                if ($nm === 'this') {
                    $this_ = __mc_refl_clo_this($c);
                } else {
                    $static[$nm] = __mc_refl_clo_cap($c, $k, $i);
                    if ($k > 8) { $refs[$nm] = true; }
                }
            }
        }
        if (count($static) > 0) { $d['static'] = $static; }
        if ($this_ !== null) { $d['this'] = $this_; }
        if ($p[3] !== '') {
            $pa = [];
            foreach (explode(',', $p[3]) as $nm) {
                if ($nm[0] === '?') { $pa[substr($nm, 1)] = '<optional>'; }
                else { $pa[$nm] = '<required>'; }
            }
            $d['parameter'] = $pa;
        }
    }
    echo 'object(Closure)#', (string)spl_object_id($c), ' (', (string)count($d), ") {\n";
    foreach ($d as $key => $e) {
        echo $pad, '  ["', $key, "\"]=>\n", $pad, '  ';
        if ($key !== 'static') { __mir_var_dump($e, $indent + 1); continue; }
        echo 'array(', (string)count($e), ") {\n";
        foreach ($e as $nm => $v) {
            echo $pad, '    ["', $nm, "\"]=>\n", $pad, '    ';
            if (isset($refs[$nm])) { echo '&'; }
            __mir_var_dump($v, $indent + 2);
        }
        echo $pad, "  }\n";
    }
    echo $pad, "}\n";
}

PHP;
        $dispatch = ($this->nativePrinters ? '' : $closure) . "function __mir_dump_object(mixed \$v, int \$indent): void {\n"
            . "  \$pad = ''; \$jj = 0; while (\$jj < \$indent) { \$pad = \$pad . '  '; \$jj = \$jj + 1; }\n"
            // An enum-case singleton renders `enum(Enum::Case)` — detected via its
            // class descriptor before the class-id dispatch (enums aren't classes here).
            . "  \$en = __mir_enum_name(\$v); if (\$en !== '') { " . $enumDebug . "echo 'enum(', \$en, \")\\n\"; return; }\n"
            . ($this->nativePrinters ? '' : "  if (\$v instanceof \\Closure) { __mir_dump_closure(\$v, \$indent, \$pad); return; }\n")
            . "  switch (__mir_object_class_id(\$v)) {\n";
        $arm = 0;
        foreach ($names as $cname) {
            $cd = $this->classTable[$cname];
            if ($this->declaresMethod($cname, '__debugInfo')) { $sawDebugInfo = true; }
            // Most classes print through the generic walk below. An arm is only
            // for what the (array) view cannot say: a slot that may be
            // uninitialized (printed `uninitialized(T)`, by its declared type)
            // and an erased #[TypeDef] slot rebuilt from its carrier.
            $needsArm = $this->maybeUninitIn($cd) !== [];
            foreach ($cd->propertyTypes as $pt) {
                $tdc0 = $pt->typeDefClass();
                if ($tdc0 !== null && isset($this->classTable[$tdc0]) && $this->classTable[$tdc0]->typeDefProp !== '') { $needsArm = true; }
            }
            if (!$needsArm) { continue; }
            $props = $this->visibleProps($cd);
            $pc = (string)\count($props);
            $helper = '__mir_dump_object_arm_' . \substr(\sha1($cname), 0, 12);
            $body .= "function " . $helper . "(mixed \$v, int \$indent, string \$pad): void {\n"
                . "  if (\$v instanceof \\" . $cname . ") {\n";
            // __debugInfo REPLACES the walk — both the declared slots and the
            // bag, exactly as php does. The count is the returned array's, and
            // its keys are printed as ARRAY keys (an int key is bare).
            if ($this->declaresMethod($cname, '__debugInfo')) {
                $sawDebugInfo = true;
                $body .= "    \$d = \$v->__debugInfo();\n"
                    . "    echo 'object(" . $cd->display() . ")#', (string)spl_object_id(\$v), ' (', (string)count(\$d), \") {\\n\";\n"
                    . "    __mir_dump_debug_body(\$d, \$indent);\n"
                    . "    echo \$pad, \"}\\n\"; return;\n  }\n}\n";
            } else {
                // php counts only the INITIALIZED properties.
                $maybe = $this->maybeUninitIn($cd);
                if ($maybe !== []) {
                    $body .= "    \$cnt = " . (string)(\count($props) - \count($maybe)) . ";\n";
                    foreach ($maybe as $mp => $_m) {
                        $body .= "    if (__mir_prop_inited(\$v, '" . $mp . "')) { \$cnt = \$cnt + 1; }\n";
                    }
                    $pc = "' . (string)\$cnt . '";
                }
                if ($cd->usesBag()) {
                    $pcx = $maybe !== [] ? '$cnt' : $pc;
                    $body .= "    \$bag = \\__mir_obj_bag(\$v);\n"
                        . "    echo 'object(" . $cd->display() . ")#', (string)spl_object_id(\$v), ' (', (string)(" . $pcx . " + count(\$bag)), \") {\\n\";\n";
                } else {
                    $body .= "    echo 'object(" . $cd->display() . ")#' . (string)spl_object_id(\$v) . ' (" . $pc . ") {' . \"\\n\";\n";
                }
                foreach ($props as $p) {
                    // php marks a non-public slot: `["p":protected]`, `["p":"Declaring":private]`.
                    $vis = '';
                    $shown = $cd->propDisplayName($p);
                    if (isset($cd->propertyMeta[$p])) {
                        $pm = $cd->propertyMeta[$p];
                        if ($pm->visibility === 'protected') { $vis = ':protected'; }
                        if ($pm->visibility === 'private') {
                            $vis = ':"' . \ltrim($pm->declaringClass !== '' ? $pm->declaringClass : $cname, '\\') . '":private';
                        }
                    }
                    $tdc = isset($cd->propertyTypes[$p]) ? $cd->propertyTypes[$p]->typeDefClass() : null;
                    if ($tdc !== null && isset($this->classTable[$tdc]) && $this->classTable[$tdc]->typeDefProp !== '') {
                        // An erased #[TypeDef] slot is its carrier scalar: rebuild the
                        // one-field object php prints, from the carrier.
                        $tdd = $this->classTable[$tdc];
                        $body .= "    echo \$pad, '  [\"" . $shown . "\"" . $vis . "]=>', \"\\n\", \$pad, '  ';"
                            . " echo 'object(" . $tdd->display() . ")#1 (1) {', \"\\n\", \$pad, '    [\"" . $tdd->typeDefProp . "\"]=>', \"\\n\", \$pad, '    ';"
                            . " __mir_var_dump(\$v->" . $p . "->" . $tdd->typeDefProp . ", \$indent + 2); echo \$pad, \"  }\\n\";\n";
                        continue;
                    }
                    if (isset($maybe[$p])) {
                        $th = isset($cd->propertyMeta[$p]) ? \ltrim($cd->propertyMeta[$p]->typeHint, '\\') : '';
                        $body .= "    if (__mir_prop_inited(\$v, '" . $p . "')) {\n"
                            . "    echo \$pad, '  [\"" . $shown . "\"" . $vis . "]=>', \"\\n\", \$pad, '  '; __mir_var_dump(\$v->" . $p . ", \$indent + 1);\n"
                            . "    } else { echo \$pad, '  [\"" . $shown . "\"" . $vis . "]=>', \"\\n\", \$pad, '  uninitialized(" . $th . ")', \"\\n\"; }\n";
                        continue;
                    }
                    $body .= "    echo \$pad, '  [\"" . $shown . "\"" . $vis . "]=>', \"\\n\", \$pad, '  '; __mir_var_dump(\$v->" . $p . ", \$indent + 1);\n";
                }
                if ($cd->usesBag()) {
                    $body .= "    foreach (\$bag as \$bk => \$bv) {\n"
                        . "      echo \$pad, '  [\"', \$bk, \"\\\"]=>\\n\", \$pad, '  ';\n"
                        . "      __mir_var_dump(\$bv, \$indent + 1);\n"
                        . "    }\n";
                }
                $body .= "    echo \$pad, \"}\\n\"; return;\n  }\n}\n";
            }
            $dispatch .= "    case " . (string)$cd->classId . ": " . $helper . "(\$v, \$indent, \$pad); return;\n";
            $arm = $arm + 1;
        }
        $dispatch .= "  }\n";
        // The generic walk: php's own form is the (array) view, declared slots in
        // order under visibility-mangled keys, the bag last, and its count.
        $dispatch .= "  if (!(\$v instanceof \\stdClass)) {\n";
        if ($sawDebugInfo) {
            $dispatch .= "    if (method_exists(\$v, '__debugInfo')) {\n"
                . "      \$dd = \$v->__debugInfo();\n"
                . "      echo 'object(', get_class(\$v), ')#', (string)spl_object_id(\$v), ' (', (string)count(\$dd), \") {\\n\";\n"
                . "      __mir_dump_debug_body(\$dd, \$indent);\n"
                . "      echo \$pad, \"}\\n\"; return;\n"
                . "    }\n";
        }
        $dispatch .= "    \$view = (array)\$v;\n"
            . "    echo 'object(', get_class(\$v), ')#', (string)spl_object_id(\$v), ' (', (string)count(\$view), \") {\\n\";\n"
            . "    foreach (\$view as \$k => \$val) {\n"
            . "      echo \$pad, '  [', __mir_dump_debug_key((string)\$k), \"]=>\\n\", \$pad, '  ';\n"
            . ($native ? "      if (__nat_elem_ref(\$view, \$k)) { echo '&'; }\n" : '')
            . "      __mir_var_dump(\$val, \$indent + 1);\n"
            . "    }\n"
            . "    echo \$pad, \"}\\n\"; return;\n"
            . "  }\n"
            . "  \$arr = \\__mir_obj_bag(\$v);\n"
            . "  echo 'object(stdClass)#', (string)spl_object_id(\$v), ' (', (string)count(\$arr), \") {\\n\";\n"
            . "  foreach (\$arr as \$k => \$val) {\n"
            . "    echo \$pad, '  [\"', \$k, \"\\\"]=>\\n\", \$pad, '  ';\n"
            . ($native ? "    if (__nat_elem_ref(\$arr, \$k)) { echo '&'; }\n" : '')
            . "    __mir_var_dump(\$val, \$indent + 1);\n"
            . "  }\n"
            . "  echo \$pad, \"}\\n\";\n}\n";
        // The __debugInfo body is a helper, not an arm, and only a program that
        // declares the method pays for it. It takes the array as `mixed` ON
        // PURPOSE: `__debugInfo(): array` is a bare `array` hint, which erases
        // its element to unknown, so a `$k => $v` foreach in the arm above would
        // hand __mir_var_dump the raw word. Crossing a `mixed` parameter makes
        // it a cell array by construction — the one shape the walk can read.
        if ($sawDebugInfo) {
            $body .= "function __mir_dump_debug_body(mixed \$d, int \$indent): void {\n"
                . "  \$pad = ''; \$jj = 0; while (\$jj < \$indent) { \$pad = \$pad . '  '; \$jj = \$jj + 1; }\n"
                . "  foreach (\$d as \$k => \$val) {\n"
                . "    if (is_int(\$k)) { echo \$pad, '  [', (string)\$k, \"]=>\\n\", \$pad, '  '; }\n"
                . "    else { echo \$pad, '  [', __mir_dump_debug_key((string)\$k), \"]=>\\n\", \$pad, '  '; }\n"
                . "    __mir_var_dump(\$val, \$indent + 1);\n"
                . "  }\n}\n";
        }
        // A mangled key names a non-public property, as in php's own debug
        // table: "\0*\0p" protected, "\0Class\0p" private. The generic walk
        // reads every key through it.
        $body .= "function __mir_dump_debug_key(string \$k): string {\n"
                . "  if (\$k === '' || \$k[0] !== \"\\0\") { return '\"' . \$k . '\"'; }\n"
                . "  \$p = strpos(\$k, \"\\0\", 1);\n"
                . "  if (\$p === false) { return '\"' . \$k . '\"'; }\n"
                . "  \$c = substr(\$k, 1, \$p - 1);\n"
                . "  \$n = substr(\$k, \$p + 1);\n"
                . "  if (\$c === '*') { return '\"' . \$n . '\":protected'; }\n"
                . "  return '\"' . \$n . '\":\"' . \$c . '\":private';\n}\n";
        $src = $body . $dispatch;
        // native's walk prints php's `&` before a shared reference element (prelude/native/printers.php, the only caller)
        return $native ? \str_replace('__mir_var_dump(', '__nat_var_dump(', $src) : $src;
    }

    /**
     * The properties of `$cd` a generated walker must ask `__mir_prop_inited`
     * about before reading ({@see \Compile\Mir\ClassDef::$propertyMaybeUninit});
     * empty for a prelude class, whose layout carries no init bitmap.
     *
     * @return array<string, bool>
     */
    /**
     * The properties a dump / serialize walk prints: every slot except the
     * VIRTUAL hooked ones, which php leaves out of all of them.
     *
     * @return string[]
     */
    private function visibleProps(\Compile\Mir\ClassDef $cd): array
    {
        $out = [];
        foreach ($cd->propertyNames as $p) {
            if (!isset($cd->virtualProps[$p])) { $out[] = $p; }
        }
        return $out;
    }

    /**
     * @return array<string,bool>
     */
    private function maybeUninitIn(\Compile\Mir\ClassDef $cd): array
    {
        if ($cd->isPreludeClass || $cd->isExternClass || $cd->isStruct) { return []; }
        $out = [];
        foreach ($cd->propertyNames as $p) {
            if (isset($cd->propertyMaybeUninit[$p])) { $out[$p] = true; }
        }
        return $out;
    }

    /** Class names the unconditional prelude files declare, filled once.
     *  @var array<string, bool> */
    private array $basePreludeClasses = [];
    private bool $basePreludeScanned = false;

    private function isBasePreludeClass(string $cname): bool
    {
        if (!$this->basePreludeScanned) {
            $this->basePreludeScanned = true;
            $m = [];
            \preg_match_all('/^\s*(?:abstract\s+|final\s+)*class\s+([A-Za-z_][A-Za-z0-9_]*)/m',
                $this->exceptionsSrc . $this->resourceSrc . $this->backtraceSrc, $m);
            foreach ($m[1] as $n) { $this->basePreludeClasses[$n] = true; }
        }
        return isset($this->basePreludeClasses[$cname]);
    }

    /**
     * The class table sorted most-derived-first, with the classes that have no
     * object to walk removed (stdClass — the dynamic-bag fallback handles it;
     * a `#[Struct]`, which has no header; a `#[TypeDef]`, whose class does not
     * exist at runtime, so an `instanceof` arm for one would make CheckTypeDefs
     * reject the compiler's OWN generated code and blame the user's program).
     *
     * Depth-DESC matters: a subclass must be matched before its base, and a
     * reified specialization before its origin.
     *
     * @return string[]
     */
    private function walkerReaches(string $cname): bool
    {
        if (isset($this->walkerReachableClasses[$cname])) { return true; }
        // The roots are names AS WRITTEN in the source — `new A` inside
        // `namespace App` roots `A`, not `App\A`. Matching the last segment
        // over-approximates (every class of that short name keeps its arm) and
        // never misses: a namespaced class without an arm fell to the bag walk
        // and var_dump / serialize / var_export read a declared object as a
        // bag (SIGSEGV).
        $p = \strrpos($cname, '\\');
        return $p !== false && isset($this->walkerReachableClasses[\substr($cname, $p + 1)]);
    }

    /**
     * @param bool $all every class, not only the ones a walker reaches (a `__toString` arm must not depend on reachability)
     * @return string[]
     */
    private function walkableClassesDerivedFirst(bool $all = false): array
    {
        $names = [];
        $depths = [];
        foreach ($this->classTable as $cname => $cd) {
            if ($cname === "stdClass") { continue; }
            if ($cd->isStruct) { continue; }
            if ($this->isTypeDef($cname)) { continue; }
            if ($this->walkerReachabilityKnown && !$all) {
                // A prelude class is born inside a builtin (date_create(),
                // IntlTimeZone::createTimeZone()), where no user `new` names it;
                // without an arm the bag walk reads a declared object as a bag.
                // The unconditional files (the Throwable tree) stay demand-rooted:
                // an arm for each would grow every var_dump program by ~70 KB.
                $keep = ($cd->isPreludeClass && !$this->isBasePreludeClass($cname))
                    || $this->walkerReaches($cname);
                $cur = $cd->parent;
                while (!$keep && $cur !== "" && isset($this->classTable[$cur])) {
                    $keep = $this->walkerReaches($cur);
                    $cur = $this->classTable[$cur]->parent;
                }
                // The XML prelude is demand-loaded from builtin calls, so its
                // SimpleXMLElement classes do not appear in the user AST roots.
                // Keep them as explicit walker roots: magic properties and
                // ArrayAccess return these objects through erased `mixed` cells.
                if (!$keep && $this->xmlSrc !== ''
                    && ($cname === 'SimpleXMLElement' || $cname === 'SimpleXMLIterator')) {
                    $keep = true;
                }
                if (!$keep) { continue; }
            }
            $names[] = $cname;
            $depths[] = $this->classDepth($cname);
        }
        $n = count($names);
        $i = 0;
        while ($i < $n) {
            $max = $i;
            $j = $i + 1;
            while ($j < $n) {
                if ($depths[$j] > $depths[$max]) { $max = $j; }
                $j = $j + 1;
            }
            if ($max !== $i) {
                $tn = $names[$i]; $names[$i] = $names[$max]; $names[$max] = $tn;
                $td = $depths[$i]; $depths[$i] = $depths[$max]; $depths[$max] = $td;
            }
            $i = $i + 1;
        }
        return $names;
    }
    private function methodOwnerClass(string $cls, string $m): string
    {
        $c = $cls;
        while ($c !== "" && isset($this->classTable[$c])) {
            if (isset($this->classTable[$c]->methodNames[$m])) { return $c; }
            $c = $this->classTable[$c]->parent;
        }
        return "";
    }
    private function declaresMethod(string $cls, string $m): bool
    {
        $c = $cls;
        while ($c !== '' && isset($this->classTable[$c])) {
            if (isset($this->classTable[$c]->methodNames[$m])) { return true; }
            $c = $this->classTable[$c]->parent;
        }
        return false;
    }

    /** `$s` as the BODY of a double-quoted PHP literal (no surrounding quotes).
     *  Every byte the lexer could reinterpret is escaped: a NUL becomes the
     *  three-digit octal `\000` (the parser's octal escape spans 1-3 digits, and
     *  neither a property name nor a class name can start with a digit, so the
     *  run is unambiguous). */
    private function dqBody(string $s): string
    {
        $out = '';
        $n = \strlen($s);
        $i = 0;
        while ($i < $n) {
            $c = \substr($s, $i, 1);
            $o = \ord($c);
            if ($o === 0) { $out .= '\\000'; }
            else if ($c === '\\') { $out .= '\\\\'; }
            else if ($c === '"') { $out .= '\\"'; }
            else if ($c === '$') { $out .= '\$'; }
            else { $out .= $c; }
            $i = $i + 1;
        }
        return $out;
    }

    /**
     * php's serialized property key for `$prop` of class `$cname`: `prop` when
     * public, `"\0*\0prop"` when protected, `"\0<DeclaringClass>\0prop"` when
     * private — and the DECLARING class, so a private inherited by a subclass
     * still names its origin (php: `O:1:"Q":4:{…s:4:"\0P\0c";…}`).
     */
    private function serPropKey(string $cname, string $prop): string
    {
        $cd = $this->classTable[$cname];
        $meta = $cd->propertyMeta[$prop] ?? null;
        if ($meta === null) { return $prop; }
        if ($meta->visibility === 'protected') { return "\0" . '*' . "\0" . $prop; }
        if ($meta->visibility === 'private') {
            $decl = $meta->declaringClass !== '' ? $meta->declaringClass : $cname;
            return "\0" . $decl . "\0" . $meta->name;
        }
        return $prop;
    }

    /**
     * PHP source for `__mc_ser_object` — serialize()'s object arm in the PHP
     * walker. The native writer ({@see \Compile\Mir\RuntimeLibrary::serEnc})
     * serializes objects itself; a value reaches this walker only when native
     * bailed somewhere in it, so the arm is one generic walk over the object's
     * `(array)` view — php's own form: declared slots in order under
     * visibility-mangled keys, uninitialized ones left out, the bag last, every
     * key a string. The class table only decides whether `__serialize` needs a
     * run-time test.
     *
     * Called only from `__mc_ser_val`, which has already counted this value, so
     * `$st->n` IS the slot php would record for a back-reference.
     */
    private function serObjectSrc(): string
    {
        $sawSerialize = false;
        foreach ($this->classTable as $cname => $cd) {
            if ($this->declaresMethod($cname, '__serialize')) { $sawSerialize = true; break; }
        }
        $src = "function __mc_ser_object(mixed \$v, __McSerSt \$st): string {\n"
            // BEFORE the id map: a \Resource IS an object to us (php says it is
            // not) and php serializes any resource as the integer 0. It CONSUMES
            // a slot but is never RECORDED, so a repeat is `i:0;` again.
            . "  if (\$v instanceof \\Resource) { return 'i:0;'; }\n"
            // An object occupies ONE slot however many times it appears; every
            // later occurrence is `r:<that slot>`, enum cases included.
            . "  \$id = spl_object_id(\$v);\n"
            . "  if (isset(\$st->seen[\$id])) { return 'r:' . (string)\$st->seen[\$id] . ';'; }\n"
            . "  \$st->seen[\$id] = \$st->n;\n"
            . "  \$en = __mir_enum_name(\$v);\n"
            . "  if (\$en !== '') {\n"
            . "    \$nm = str_replace('::', ':', \$en);\n"
            . "    return 'E:' . (string)strlen(\$nm) . ':\"' . \$nm . '\";';\n"
            . "  }\n"
            . "  if (\$v instanceof \\Closure) { throw new \\Exception(\"Serialization of 'Closure' is not allowed\"); }\n"
            . "  \$cn = get_class(\$v);\n"
            . "  \$head = 'O:' . (string)strlen(\$cn) . ':\"' . \$cn . '\":';\n";
        if ($sawSerialize) {
            // php 7.4+: __serialize REPLACES the property walk. Its keys go out
            // verbatim (int or string), no mangling. The array is kept alive
            // to the end: an object born inside it must not free its id for a
            // later object to be mistaken for (`r:`).
            $src .= "  if (method_exists(\$v, '__serialize')) {\n"
                . "    \$d = \$v->__serialize();\n"
                . "    \$st->keep[] = \$d;\n"
                . "    return \$head . __mc_ser_pairs(\$d, \$st);\n"
                . "  }\n";
        }
        $src .= "  \$view = (array)\$v;\n"
            . "  \$out = \$head . (string)count(\$view) . ':{';\n"
            . "  foreach (\$view as \$k => \$val) {\n"
            . "    \$out = \$out . __mc_ser_str((string)\$k) . __mc_ser_val(\$val, \$st);\n"
            . "  }\n"
            . "  return \$out . '}';\n}\n";
        if ($sawSerialize) {
            // `mixed` ON PURPOSE: `__serialize(): array` is a bare `array`, whose
            // element type is erased; through a `mixed` parameter it is a cell
            // array by construction ({@see dumpObjectSrc}'s debug body).
            $src .= "function __mc_ser_pairs(mixed \$d, __McSerSt \$st): string {\n"
                . "  \$b = (string)count(\$d) . ':{';\n"
                . "  foreach (\$d as \$k => \$val) {\n"
                . "    if (is_int(\$k)) { \$b = \$b . 'i:' . (string)\$k . ';'; }\n"
                . "    else { \$b = \$b . __mc_ser_str((string)\$k); }\n"
                . "    \$b = \$b . __mc_ser_val(\$val, \$st);\n"
                . "  }\n"
                . "  return \$b . '}';\n}\n";
        }
        return $src;
    }

    /**
     * PHP source for `__mir_print_r_object` — print_r's object arm, written
     * from the complete class table, same point and pattern as
     * {@see dumpObjectSrc}. php's shape: `Class Object\n<pad>(\n` then one
     * `<pad>    [name] => value\n` per property — a protected one keyed
     * `[name:protected]`, a private one `[name:Declaring:private]` — and
     * `<pad>)\n`. `__debugInfo()` replaces the walk; an enum case prints
     * `Enum Enum[:backing]` over `name` (and `value`).
     */
    private function printRObjectSrc(): string
    {
        // One generic walk over the object's `(array)` view, php's own definition
        // of print_r's object form: declared properties in order with mangled
        // keys (`\0*\0p`, `\0Class\0p`, which __mir_print_r_debug_key renders as
        // `p:protected` / `p:Class:private`), uninitialized ones left out, the
        // dynamic bag last. It replaced one generated arm per class: 1225 of
        // them on a Symfony app, 16% of the generated MIR every inference run
        // walked and ~24 MB of IR.
        $body = "function __mir_print_r_obj_map(string \$head, mixed \$d, int \$indent, string \$pad): string {\n"
            . "  \$out = \$head . \"\\n\" . \$pad . \"(\\n\";\n"
            . "  foreach (\$d as \$k => \$val) {\n"
            . "    \$out = \$out . \$pad . '    [' . __mir_print_r_debug_key((string)\$k) . '] => ' . __mir_print_r_str(\$val, \$indent + 8) . \"\\n\";\n"
            . "  }\n"
            . "  return \$out . \$pad . \")\\n\";\n}\n"
            // A mangled key ({@see dumpObjectSrc}): `p:protected`, `p:Class:private`.
            . "function __mir_print_r_debug_key(string \$k): string {\n"
            . "  if (\$k === '' || \$k[0] !== \"\\0\") { return \$k; }\n"
            . "  \$p = strpos(\$k, \"\\0\", 1);\n"
            . "  if (\$p === false) { return \$k; }\n"
            . "  \$c = substr(\$k, 1, \$p - 1);\n"
            . "  \$n = substr(\$k, \$p + 1);\n"
            . "  if (\$c === '*') { return \$n . ':protected'; }\n"
            . "  return \$n . ':' . \$c . ':private';\n}\n";
        $dispatch = "function __mir_print_r_object(mixed \$v, int \$indent): string {\n"
            . "  \$pad = str_repeat(' ', \$indent);\n"
            // An enum case, before the class-id dispatch (enums are not classes
            // here): `Enum Enum[:backing]` over its property view. The view is
            // taken off the un-narrowed cell — the one shape that answers it.
            . "  \$en = __mir_enum_name(\$v);\n"
            . "  if (\$en !== '') {\n"
            . "    \$d = (array)\$v;\n"
            . "    \$head = substr(\$en, 0, (int)strrpos(\$en, '::')) . ' Enum';\n"
            . "    if (array_key_exists('value', \$d)) { \$head = \$head . (is_int(\$d['value']) ? ':int' : ':string'); }\n"
            . "    if (method_exists(\$v, '__debugInfo')) { \$d = \$v->__debugInfo(); }\n"
            . "    return __mir_print_r_obj_map(\$head, \$d, \$indent, \$pad);\n"
            . "  }\n"
            // A closure carries no property table.
            . "  if (\$v instanceof \\Closure) { return \"Closure Object\\n\" . \$pad . \"(\\n\" . \$pad . \")\\n\"; }\n"
            // `__debugInfo()` replaces the walk. Through a local, then a `mixed`
            // parameter: a bare-`array` return erases its element ({@see dumpObjectSrc}).
            . "  if (method_exists(\$v, '__debugInfo')) {\n"
            . "    \$d = \$v->__debugInfo();\n"
            . "    return __mir_print_r_obj_map(get_class(\$v) . ' Object', \$d, \$indent, \$pad);\n"
            . "  }\n"
            . "  return __mir_print_r_obj_map(get_class(\$v) . ' Object', (array)\$v, \$indent, \$pad);\n}\n";
        return $body . $dispatch;
    }

    /**
     * PHP source for `__mir_export_object` — var_export's object arm, written
     * from the complete class table, same point and pattern as
     * {@see dumpObjectSrc} and {@see serObjectSrc}.
     *
     * ⚠ php does NOT call `__set_state` from var_export. It only PRINTS a literal
     * naming the method — `eval()` of that literal is what would call it, and
     * there is no eval here. So the deliverable is the literal's exact TEXT, for
     * every class, whether or not it declares `__set_state`; php prints the same
     * thing either way. Nobody should later "fix" this into a call.
     *
     * Indent contract: see {@see __mir_var_export} in prelude/var_export.php.
     * Keys sit at `$indent + 3`, the close at `$indent`, values recurse at
     * `$indent + 2`, and a nested value breaks the line first.
     */
    private function exportObjectSrc(): string
    {
        // One generic walk over the object's `(array)` view, as {@see printRObjectSrc}:
        // var_export prints every slot by its bare name (the mangled visibility
        // prefix dropped) and a dynamic key quoted, in the view's order. It
        // replaced one generated arm per class (1225 on a Symfony app).
        $body = "function __mir_export_key(string \$k): string {\n"
            . "  if (\$k === '' || \$k[0] !== \"\\0\") { return \$k; }\n"
            . "  \$p = strpos(\$k, \"\\0\", 1);\n"
            . "  return \$p === false ? \$k : substr(\$k, \$p + 1);\n}\n";
        $dispatch = "function __mir_export_object(mixed \$v, int \$indent): string {\n"
            . "  \$pad = str_repeat(' ', \$indent);\n"
            . "  \$ipad = \$pad . '   ';\n"
            . "  \$lead = \$indent > 0 ? (\"\\n\" . \$pad) : '';\n"
            . "  \$en = __mir_enum_name(\$v);\n"
            . "  if (\$en !== '') { return \$lead . '\\\\' . \$en; }\n";
        // A VIRTUAL hooked property is in var_export's output (read through its
        // get hook) but not in the (array) view, so a class that has one keeps
        // its own arm.
        foreach ($this->walkableClassesDerivedFirst() as $cname) {
            $cd = $this->classTable[$cname];
            if ($cd->virtualProps === []) { continue; }
            $helper = '__mir_export_object_hooked_' . (string)$cd->classId;
            $body .= "function " . $helper . "(mixed \$v, int \$indent, string \$pad, string \$ipad, string \$lead): string {\n"
                . "  \$out = \$lead . \"\\\\" . $this->dqBody($cd->display()) . "::__set_state(array(\\n\";\n";
            foreach ($cd->propertyNames as $p) {
                $line = "\$out = \$out . \$ipad . \"'" . $cd->propDisplayName($p) . "' => \" . __mir_var_export(\$v->"
                    . $p . ", \$indent + 2) . \",\\n\";";
                $body .= isset($this->maybeUninitIn($cd)[$p])
                    ? "  if (__mir_prop_inited(\$v, '" . $p . "')) { " . $line . " }\n"
                    : "  " . $line . "\n";
            }
            if ($cd->usesBag()) {
                $body .= "  foreach (\\__mir_obj_bag(\$v) as \$bk => \$bv) {\n"
                    . "    \$out = \$out . \$ipad . \"'\" . __mc_var_export_qstr((string)\$bk) . \"' => \" . __mir_var_export(\$bv, \$indent + 2) . \",\\n\";\n"
                    . "  }\n";
            }
            $body .= "  return \$out . \$pad . '))';\n}\n";
            // The EXACT class: a subclass without its own arm must not print
            // through its parent's slot list.
            $dispatch .= "  if (__mir_object_class_id(\$v) === " . (string)$cd->classId . ") { return " . $helper . "(\$v, \$indent, \$pad, \$ipad, \$lead); }\n";
        }
        $dispatch .= "  if (!(\$v instanceof \\stdClass) && !(\$v instanceof \\Closure)) {\n"
            . "    \$out = \$lead . '\\\\' . get_class(\$v) . \"::__set_state(array(\\n\";\n"
            . "    foreach ((array)\$v as \$k => \$val) {\n"
            // A property name is a string to php, `7` included: the (array) view
            // made a numeric one an int key, var_export still quotes it.
            . "      \$ks = \"'\" . __mc_var_export_qstr(__mir_export_key((string)\$k)) . \"'\";\n"
            . "      \$out = \$out . \$ipad . \$ks . ' => ' . __mir_var_export(\$val, \$indent + 2) . \",\\n\";\n"
            . "    }\n"
            . "    return \$out . \$pad . '))';\n"
            . "  }\n";
        $dispatch = $dispatch
            . "  \$out = \$lead . \"(object) array(\\n\";\n"
            . "  foreach (\\__mir_obj_bag(\$v) as \$k => \$val) {\n"
            // a property name, `1` included (the bag keeps it an int key)
            . "    \$ks = \"'\" . __mc_var_export_qstr((string)\$k) . \"'\";\n"
            . "    \$out = \$out . \$ipad . \$ks . ' => ' . __mir_var_export(\$val, \$indent + 2) . \",\\n\";\n"
            . "  }\n"
            . "  return \$out . \$pad . ')';\n}\n";
        return $body . $dispatch;
    }

    private function reflEnumMetaSrc(): string
    {
        $src = "function __mc_enum_meta(string \$cls): mixed {\n";
        foreach ($this->classDecls as $cname => $decl) {
            if ($this->declKind($decl) !== 'enum') { continue; }
            $backing = $this->declEnumBacking($decl);
            $q = $this->dqBody($cname);
            $src .= "  if (\$cls === \"" . $q . "\") { return __mir_to_cell(['backing' => \""
                 . $this->dqBody($backing) . "\", 'cases' => \\" . $cname . "::cases()]); }\n";
        }
        return $src . "  return null;\n}\n";
    }

    /** `kind` / `enumBackingType` through a typed param, so the field read takes
     *  the right offset under the self-host ({@see declConsts}'s reason). */
    private function declKind(\Parser\Ast\ClassDecl $d): string { return $d->kind; }

    private function declEnumBacking(\Parser\Ast\ClassDecl $d): string
    {
        return $d->enumBackingType === null ? '' : $d->enumBackingType;
    }

    private bool $uninitArmsEmitted = false;

    /**
     * `__mc_uninit_<classId>()`: one constructor-less allocation per class, shared
     * by `__mc_refl_alloc` and `__mc_unser_alloc` and emitted with whichever comes
     * first. Inlined into the name tree, every class's whole slot initialisation
     * made each of the two one function of 128K IR lines in a Laravel build.
     */
    private function uninitArmsSrc(): string
    {
        if ($this->uninitArmsEmitted) { return ''; }
        $this->uninitArmsEmitted = true;
        $src = '';
        $rows = [];
        $lower = [];
        /** @var array<int, string> $leaves index => its call */
        $leaves = [];
        foreach ($this->walkableClassesDerivedFirst() as $cname) {
            $id = \substr(\sha1($cname), 0, 12);
            $class = $this->dqBody($cname);
            $guard = $this->classTable[$cname]->isAbstract
                ? 'if ($rejectAbstract) { throw new \Error("Cannot instantiate abstract class ' . $class . '"); } '
                : '';
            $src .= 'function __mc_uninit_' . $id . '(bool $rejectAbstract): mixed { ' . $guard
                . 'return __mc_new_uninit("' . $class . '");' . " }\n";
            $rows[] = "'" . \addcslashes($cname, "'\\") . "' => " . (string)\count($leaves);
            $lower[] = "'" . \addcslashes(\strtolower($cname), "'\\") . "' => " . (string)\count($leaves);
            $leaves[] = 'return __mc_uninit_' . $id . '($rejectAbstract);';
        }
        // The name is looked up in a static map (data), then a balanced tree of integer
        // compares picks the arm: the crc32 tree with a string compare per leaf, once in
        // each of the two callers, was 2 x 112K IR lines in a Laravel build.
        // A class name is case-insensitive: a spelling other than the declared one takes the lowercase map.
        return $src . "function __mc_uninit_ci(string \$cls): int {\n"
            . '  static $__lx = [' . \implode(', ', $lower) . "];\n"
            . "  return \$__lx[strtolower(\$cls)] ?? -1;\n}\n"
            . "function __mc_uninit_by_name(string \$cls, bool \$rejectAbstract = false): mixed {\n"
            . '  static $__ix = [' . \implode(', ', $rows) . "];\n"
            . "  \$__i = \$__ix[\$cls] ?? -1;\n"
            . "  if (\$__i < 0) { \$__i = __mc_uninit_ci(\$cls); }\n"
            . self::intTreeSrc('$__i', $leaves, 0, \count($leaves))
            . "  return null;\n}\n";
    }

    /**
     * A balanced tree of `<` compares over `$var` in [lo, hi), each leaf running `$leaves[i]`.
     *
     * @param array<int, string> $leaves
     */
    private static function intTreeSrc(string $var, array $leaves, int $lo, int $hi): string
    {
        if ($hi - $lo <= 2) {
            $o = '';
            for ($i = $lo; $i < $hi; $i = $i + 1) {
                $o .= 'if (' . $var . ' === ' . (string)$i . ') { ' . $leaves[$i] . " }\n";
            }
            return $o;
        }
        $mid = \intdiv($lo + $hi, 2);
        return 'if (' . $var . ' < ' . (string)$mid . ") {\n" . self::intTreeSrc($var, $leaves, $lo, $mid)
            . "} else {\n" . self::intTreeSrc($var, $leaves, $mid, $hi) . "}\n";
    }

    /**
     * Dispatch over sorted integer keys split into functions of at most 64 leaves:
     * an outer tree of `<` compares picks the bucket by key range, the bucket's own
     * tree picks the leaf. No generated function grows with the class count — one
     * `switch` over every class was 107K (var_export) and 76K (print_r) IR lines in
     * a Laravel build, the giants clang holds whole.
     *
     * With `$fallThrough` a bucket answers null for a key it does not hold and the
     * dispatch continues past the tree; without it the bucket's answer is returned.
     *
     * @param array<int, string> $leaves key => statement(s), each returning
     * @return array{0: string, 1: string} the bucket functions, the dispatch code
     */
    private static function bucketTreeSrc(string $prefix, string $params, string $args, string $ret,
                                          string $keyVar, array $leaves, bool $fallThrough): array
    {
        \ksort($leaves);
        /** @var int[] $keys */
        $keys = \array_keys($leaves);
        /** @var array<int, int[]> $buckets */
        $buckets = \array_chunk($keys, 64);
        $fns = '';
        /** @var string[] $calls */
        $calls = [];
        foreach ($buckets as $b => $bk) {
            $name = $prefix . '_b' . (string)$b;
            $stmts = [];
            foreach ($bk as $k) { $stmts[] = $leaves[$k]; }
            $fns .= 'function ' . $name . '(' . $params . '): ' . $ret . " {\n"
                . self::keyTreeSrc($keyVar, $bk, $stmts, 0, \count($bk))
                . ($fallThrough ? "  return null;\n" : '') . "}\n";
            $calls[] = $fallThrough
                ? '$__bt = ' . $name . '(' . $args . '); if ($__bt !== null) { return $__bt; }'
                : 'return ' . $name . '(' . $args . ');';
        }
        /** @var int[] $firsts */
        $firsts = [];
        foreach ($buckets as $bk) { $firsts[] = $bk[0]; }
        return [$fns, self::bucketPickSrc($keyVar, $firsts, $calls, 0, \count($calls))];
    }

    /**
     * @param int[]    $keys  sorted
     * @param string[] $stmts parallel to `$keys`
     */
    private static function keyTreeSrc(string $var, array $keys, array $stmts, int $lo, int $hi): string
    {
        if ($hi - $lo <= 2) {
            $o = '';
            for ($i = $lo; $i < $hi; $i = $i + 1) {
                $o .= 'if (' . $var . ' === ' . (string)$keys[$i] . ') { ' . $stmts[$i] . " }\n";
            }
            return $o;
        }
        $mid = \intdiv($lo + $hi, 2);
        return 'if (' . $var . ' < ' . (string)$keys[$mid] . ") {\n" . self::keyTreeSrc($var, $keys, $stmts, $lo, $mid)
            . "} else {\n" . self::keyTreeSrc($var, $keys, $stmts, $mid, $hi) . "}\n";
    }

    /**
     * @param int[]    $firsts each bucket's smallest key, ascending
     * @param string[] $calls  parallel to `$firsts`
     */
    private static function bucketPickSrc(string $var, array $firsts, array $calls, int $lo, int $hi): string
    {
        if ($hi - $lo === 1) { return $calls[$lo] . "\n"; }
        $mid = \intdiv($lo + $hi, 2);
        return 'if (' . $var . ' < ' . (string)$firsts[$mid] . ") {\n" . self::bucketPickSrc($var, $firsts, $calls, $lo, $mid)
            . "} else {\n" . self::bucketPickSrc($var, $firsts, $calls, $mid, $hi) . "}\n";
    }

    private function reflAllocSrc(): string
    {
        $src = "function __mc_refl_alloc(string \$cls, bool \$rejectAbstract = false): mixed {\n"
             . "  if (\$cls === 'stdClass') { return new \\stdClass(); }\n";
        return $this->uninitArmsSrc() . $src . "  return __mc_uninit_by_name(\$cls, \$rejectAbstract);\n}\n";
    }

    /**
     * PHP source that picks the arm of one class NAME in O(log N) integer compares: the
     * name's crc32 walks a balanced tree, and only the group of names sharing that crc
     * is compared as strings. A chain of `===` made `newInstanceWithoutConstructor` and
     * `unserialize` cost O(classes) — 4-12 us at 3000 classes against php's 50 ns — and a
     * tree of `strcmp`s still paid ~12 string compares. A match falls out of its leaf (the
     * leaf `return`s); no match falls out of the tree to what follows it.
     *
     * @param string[] $names
     * @param string|callable $leaf  statement(s) for a match; `%s` is the quoted class name, or a callable taking the (unquoted) name
     */
    private function nameTreeSrc(string $var, array $names, $leaf, string $pad): string
    {
        /** @var array<int, string[]> $groups crc32 => the names with it */
        $groups = [];
        foreach ($names as $n) {
            $c = \crc32($n);
            if (!isset($groups[$c])) { $groups[$c] = []; }
            $groups[$c][] = $n;
        }
        \ksort($groups);
        /** @var int[] $keys */
        $keys = \array_keys($groups);
        $o = $pad . '$__nh = \\crc32(' . $var . ");\n";
        return $o . $this->nameTreeRange($var, $keys, $groups, 0, \count($keys), $leaf, $pad);
    }

    /**
     * @param int[]                $keys   the crc32 values, ascending
     * @param array<int, string[]> $groups
     */
    private function nameTreeRange(string $var, array $keys, array $groups, int $lo, int $hi, $leaf, string $pad): string
    {
        if ($hi <= $lo) { return ''; }
        if ($hi - $lo <= 2) {
            $o = '';
            for ($i = $lo; $i < $hi; $i = $i + 1) {
                $o .= $pad . 'if ($__nh === ' . (string)$keys[$i] . ") {\n" . $this->nameGroupSrc($var, $groups[$keys[$i]], $leaf, $pad . '  ') . $pad . "}\n";
            }
            return $o;
        }
        $mid = \intdiv($lo + $hi, 2);
        $o = $pad . 'if ($__nh === ' . (string)$keys[$mid] . ") {\n" . $this->nameGroupSrc($var, $groups[$keys[$mid]], $leaf, $pad . '  ') . $pad . "}\n";
        $o .= $pad . 'if ($__nh < ' . (string)$keys[$mid] . ") {\n";
        $o .= $this->nameTreeRange($var, $keys, $groups, $lo, $mid, $leaf, $pad . '  ');
        $o .= $pad . "} else {\n";
        $o .= $this->nameTreeRange($var, $keys, $groups, $mid + 1, $hi, $leaf, $pad . '  ');
        $o .= $pad . "}\n";
        return $o;
    }

    /** @param string[] $names the names sharing one crc32 */
    private function nameGroupSrc(string $var, array $names, $leaf, string $pad): string
    {
        $o = '';
        foreach ($names as $n) {
            $q = $this->dqBody($n);
            $stmt = \is_string($leaf) ? \str_replace('%s', $q, $leaf) : $leaf($n);
            $o .= $pad . 'if (' . $var . ' === "' . $q . '") { ' . $stmt . " }\n";
        }
        return $o;
    }
    private function unserSrc(): string
    {
        $names = $this->walkableClassesDerivedFirst();

        $alloc = "function __mc_unser_alloc(string \$cls, \\__McUnSt \$st): mixed {\n"
            // allowed_classes is purely runtime, and the closed world is an ASSET
            // here: a disallowed name and an unknown one fall out of the same
            // chain onto the same __PHP_Incomplete_Class.
            . "  if (!\$st->allowAll && !isset(\$st->allowed[strtolower(\$cls)])) { return __mc_incomplete(\$cls); }\n"
            . "  if (\$cls === 'stdClass' || (strlen(\$cls) === 8 && strtolower(\$cls) === 'stdclass')) { return new \\stdClass(); }\n";
        $alloc = $this->uninitArmsSrc() . $alloc . "  \$o = __mc_uninit_by_name(\$cls);\n  if (\$o !== null) { return \$o; }\n";
        $alloc .= "  return __mc_unser_unknown(\$cls, \$st);\n}\n";

        // ONE KEY AT A TIME, with the value as a `mixed` PARAMETER — not a
        // `$props[...]` read out of a bare-`array` param. A bare `array` hint
        // erases its element, so every read would type UNKNOWN and the slot store
        // would take the raw word: an array property got the TAGGED bits and an
        // enum property got the singleton pointer instead of its ordinal. Crossing
        // a `mixed` parameter makes the value a CELL by construction, which is the
        // one shape the typed-slot store knows how to unbox.
        // ONE function for every class instead of one arm per class (917 arms,
        // ~97k MIR nodes and ~51 MB of IR on a Symfony app). A key is a property
        // NAME: demangled, it maps through one constant table to an id, and the
        // id's leaf is `$o->name = $v`, the module's shared writer for that name,
        // which already switches on the class and stores into the typed slot. Only
        // a SHADOWED slot (a private parent slot under a name the child redeclares)
        // needs the mangled key and its class, so only such a class keeps an arm.
        // The stores run in frames named `__mc_unser_set*`: the writer skips the
        // readonly guard and the set hook there, as php's unserialize does.
        /** @var array<string, int> $ids */
        $ids = [];
        /** @var array<int, string> $leaves */
        $leaves = [];
        $shadowArms = '';
        $shadowDispatch = '';
        /** @var string[] $noBagIds */
        $noBagIds = [];
        // php's unserialize stores a typed property STRICTLY (only int widens to float), where a plain store coerces:
        // name id => class id => {@see unserHintCode}, checked before the store on every backend and path
        /** @var array<int, array<int, int>> $byId */
        $byId = [];
        /** @var array<int, array<int, int>> $msgOf class id => name id => TypeError text index */
        $msgOf = [];
        /** @var array<string, int> $ckMsg */
        $ckMsg = [];
        /** @var array<string, int> $ckSets */
        $ckSets = [];
        foreach ($names as $cname) {
            $cd = $this->classTable[$cname];
            if ($this->declaresMethod($cname, '__unserialize')) { continue; }
            if (!$cd->usesBag()) { $noBagIds[] = (string)$cd->classId . ' => true'; }
            $shadow = '';
            foreach ($cd->propertyNames as $p) {
                if (isset($cd->virtualProps[$p])) { continue; }
                $mi = 0;
                $code = $this->unserHintCode($cd, $p, $ckMsg, $ckSets, $mi);
                if ($cd->isShadowSlot($p)) {
                    $guard = $code === 0 ? '' : 'if (__mc_unser_bad($v, ' . (string)$code . ')) { $v = __mc_unser_fix($v, ' . (string)$code . ', ' . (string)$mi . '); } ';
                    $shadow .="    if (\$k === \"" . $this->dqBody($this->serPropKey($cname, $p)) . "\") { " . $guard . "\$o->" . $p . " = \$v; return true; }\n";
                    continue;
                }
                if (!isset($ids[$p])) {
                    $id = \count($ids);
                    $ids[$p] = $id;
                    $leaves[$id] = '$o->' . $p . ' = $v; return true;';
                }
                $byId[$ids[$p]][$cd->classId] = $code;
                if ($code !== 0) { $msgOf[$cd->classId][$ids[$p]] = $mi; }
            }
            if ($shadow !== '') {
                $helper = '__mc_unser_set_shadow_' . (string)$cd->classId;
                $shadowArms .= "function " . $helper . "(mixed \$o, string \$k, mixed \$v): bool {\n"
                    . "  if (\$o instanceof \\" . $cname . ") {\n" . $shadow . "  }\n  return false;\n}\n";
                $shadowDispatch .= "  if (\$cid === " . (string)$cd->classId . " && " . $helper . "(\$o, \$k, \$v)) { return; }\n";
            }
        }
        $named = '';
        $pick = '';
        if ($leaves !== []) {
            [$bfns, $pick] = self::bucketTreeSrc('__mc_unser_set_named', 'mixed $o, int $id, mixed $v',
                '$o, $id, $v', '?bool', '$id', $leaves, true);
            $named = $bfns . "function __mc_unser_set_named(mixed \$o, int \$id, mixed \$v): ?bool {\n" . $pick . "  return null;\n}\n";
        }
        $table = [];
        foreach ($ids as $p => $id) { $table[] = "'" . $p . "' => " . (string)$id; }
        $fillDispatch = $shadowArms . $named
            . "function __mc_unser_set(mixed \$o, string \$k, mixed \$v): void {\n"
            . "  \$cid = __mir_object_class_id(\$o);\n"
            . $shadowDispatch
            . "  \$k = __mc_un_demangle(\$k);\n";
        if ($leaves !== []) {
            $fillDispatch .= "  static \$ids = [" . \implode(', ', $table) . "];\n"
                . "  \$id = \$ids[\$k] ?? -1;\n";
        }
        $check = '';
        $msgMap = '';
        if ($msgOf !== []) {
            // a name every class declaring it types alike (the common case) answers from one list by its id, -1 = it varies by
            // class; a class that does not declare the name has no text (`__mc_unser_msg` -1): its value is left alone
            $flat = [];
            $vary = [];
            for ($i = 0; $i < \count($ids); $i = $i + 1) {
                $codes = \array_values(\array_unique($byId[$i] ?? [0]));
                $flat[] = \count($codes) === 1 ? (string)$codes[0] : '-1';
                if (\count($codes) === 1) { continue; }
                foreach ($byId[$i] as $cid => $code) {
                    if ($code !== 0) { $vary[$cid][] = (string)$i . ' => ' . (string)$code; }
                }
            }
            $rows = [];
            foreach ($vary as $cid => $pairs) { $rows[] = (string)$cid . ' => [' . \implode(', ', $pairs) . ']'; }
            $check = "  static \$ck = [" . \implode(', ', $flat) . "];\n"
                . "  \$c = \$ck[\$id] ?? 0;\n"
                . ($rows === [] ? '' : "  if (\$c < 0) { static \$cv = [" . \implode(', ', $rows) . "]; \$c = \$cv[\$cid][\$id] ?? 0; }\n")
                . "  if (\$c !== 0 && __mc_unser_bad(\$v, \$c)) { \$v = __mc_unser_fix(\$v, \$c, __mc_unser_msg(\$cid, \$id)); }\n";
            $rows = [];
            foreach ($msgOf as $cid => $byName) {
                $pairs = [];
                foreach ($byName as $i => $m) { $pairs[] = (string)$i . ' => ' . (string)$m; }
                $rows[] = (string)$cid . ' => [' . \implode(', ', $pairs) . ']';
            }
            $msgMap = "function __mc_unser_msg(int \$cid, int \$id): int {\n"
                . "  static \$mm = [" . \implode(', ', $rows) . "];\n  return \$mm[\$cid][\$id] ?? -1;\n}\n";
        }
        if (!$this->nativeUnserTable) {
            $fillDispatch .= $check;
        } else {
            // the per-class store table first (docs/design/native/unser-store-table.md): 0 = done; 1 = the code below,
            // which the native backend lowers only for the classes the table leaves to it
            $drop = $noBagIds === [] ? 'false' : (($leaves !== [] ? '$id < 0 && ' : '') . 'isset($nobag[$cid])');
            $fillDispatch .= ($noBagIds === [] ? '' : "  static \$nobag = [" . \implode(', ', $noBagIds) . "];\n")
                . "  if (__nat_unser_store(\$o, \$k, " . $drop . ", \$v) === 0) { return; }\n"
                // (the table checks its rows as strictly itself; it leaves a typed cell slot to the check here)
                . $check;
        }
        if ($leaves !== []) {
            $fillDispatch .= "  if (\$id >= 0 && __mc_unser_set_named(\$o, \$id, \$v) !== null) { return; }\n";
        }
        // A name no class declares is a dynamic property: a known class without a
        // bag drops it, as its own fill did; stdClass, a bag class and a class
        // outside the table take it.
        $fillDispatch .= ($noBagIds === [] ? "  \$o->\$k = \$v;\n"
                : ($this->nativeUnserTable ? '' : "  static \$nobag = [" . \implode(', ', $noBagIds) . "];\n")
                . "  if (!isset(\$nobag[\$cid])) { \$o->\$k = \$v; }\n")
            . "}\n"
            . ($this->nativeUnserTable ? "function __nat_unser_store(mixed \$o, string \$k, bool \$drop, mixed \$v): int { return \\is_object(\$o) ? 1 : 0; }\n" : '');
        // __unserialize keeps an arm per declaring class (few): the call goes to a
        // TYPED receiver, so each declaration's own `array<K, V>` parameter takes
        // the array; one erased call site coerced it to the first one's element.
        $magic = "function __mc_unser_has_magic(mixed \$o): bool {\n"
            . "  switch (__mir_object_class_id(\$o)) {\n";
        $call = "function __mc_unser_magic(mixed \$o, array \$props): void {\n"
            . "  switch (__mir_object_class_id(\$o)) {\n";
        $callBody = '';
        $magicArm = 0;
        foreach ($names as $cname) {
            if (!$this->declaresMethod($cname, '__unserialize')) { continue; }
            $cd = $this->classTable[$cname];
            $magic .= "    case " . (string)$cd->classId . ": return true;\n";
            $callHelper = '__mc_unser_magic_arm_' . \substr(\sha1($cname), 0, 12);
            $call .= "    case " . (string)$cd->classId . ": if (\$o instanceof \\" . $cname . ") { " . $callHelper . "(\$o, \$props); } return;\n";
            $callBody .= "function " . $callHelper . "(\\" . $cname . " \$o, array \$props): void {\n"
                . "  \$o->__unserialize(\$props);\n"
                . "}\n";
            $magicArm = $magicArm + 1;
        }
        $magic .= "  }\n  return false;\n}\n";
        $call = $callBody . $call . "  }\n}\n";
        // __wakeup runs once the object's own properties are in (php delays it to the end of the parse, in the same
        // completion order: innermost first); __unserialize, when the class has one, replaces it
        $wake = '';
        foreach ($names as $cname) {
            if (!$this->declaresMethod($cname, '__wakeup') || $this->declaresMethod($cname, '__unserialize')) { continue; }
            $wake .= "    case " . (string)$this->classTable[$cname]->classId . ": if (\$o instanceof \\" . $cname . ") { \$o->__wakeup(); } return;\n";
        }
        $call .= "function __mc_unser_wakeup(mixed \$o): void {\n"
            . ($wake === '' ? '' : "  switch (__mir_object_class_id(\$o)) {\n" . $wake . "  }\n") . "}\n";
        $fill = $fillDispatch . $magic . $call;
        if ($ckMsg !== []) { $fill .= $msgMap . $this->unserCheckSrc($ckMsg, $ckSets); }
        $enum = "function __mc_unser_enum(string \$spec, \\__McUnSt \$st): mixed {\n";
        foreach ($this->enumTable as $ename => $ed) {
            foreach ($ed->caseNames as $case) {
                $enum .= "  if (\$spec === \"" . $this->dqBody($ename . ':' . $case)
                    . "\") { return \\" . $ename . "::" . $case . "; }\n";
            }
        }
        $enum .= "  \$st->ok = false;\n  return null;\n}\n";

        return $alloc . $fill . $enum;
    }

    /**
     * What unserialize may store into typed `$cd::$p` without php's TypeError, 0 = anything (untyped, `mixed`,
     * `callable`, an intersection): bits null 1, false 2, true 4, int 8, float 16, string 32, array 64, any object 128
     * (`object`, or a class the program does not know), int-widens-to-float 256; the index of the hint's class set in
     * `$sets` (`A|B` => index) from bit 9. `$mi` is set to the TypeError text's index in `$msgs`.
     * @param array<string, int> $msgs
     * @param array<string, int> $sets
     */
    private function unserHintCode(ClassDef $cd, string $p, array &$msgs, array &$sets, int &$mi): int
    {
        $meta = $cd->propertyMeta[$p] ?? null;
        $h = $meta === null || $meta->isStatic ? '' : $meta->typeHint;
        if ($h === '' || \str_contains($h, '&') || \str_contains($h, '(')) { return 0; }
        $bits = $h[0] === '?' ? 1 : 0;
        $declCls = $meta->declaringClass !== '' && isset($this->classTable[$meta->declaringClass]) ? $meta->declaringClass : $cd->name;
        /** @var string[] $classes */
        $classes = [];
        foreach (\explode('|', \ltrim($h, '?')) as $part) {
            $t = \ltrim($part, '\\');
            $l = \strtolower($t);
            if ($l === 'mixed' || $l === 'callable' || $l === 'void' || $l === 'never') { return 0; }
            if ($l === 'null') { $bits |= 1; }
            elseif ($l === 'false') { $bits |= 2; }
            elseif ($l === 'true') { $bits |= 4; }
            elseif ($l === 'bool') { $bits |= 6; }
            elseif ($l === 'int') { $bits |= 8; }
            elseif ($l === 'float') { $bits |= 16 | 256; }
            elseif ($l === 'string') { $bits |= 32; }
            elseif ($l === 'array') { $bits |= 64; }
            elseif ($l === 'iterable') { $bits |= 64; $classes[] = 'Traversable'; }
            elseif ($l === 'object') { $bits |= 128; }
            elseif ($l === 'self' || $l === 'static') { $classes[] = $declCls; }
            elseif ($l === 'parent' && $this->classTable[$declCls]->parent !== '') { $classes[] = $this->classTable[$declCls]->parent; }
            elseif ($this->classIsDeclared($t)) { $classes[] = $t; }
            else { $bits |= 128; }
        }
        if (($bits & 8) !== 0) { $bits &= ~256; }
        $ei = 0;
        if (($bits & 128) === 0 && $classes !== []) {
            \sort($classes);
            $set = \implode('|', \array_unique($classes));
            if (!isset($sets[$set])) { $sets[$set] = \count($sets) + 1; }
            $ei = $sets[$set];
        }
        $decl = $this->classTable[$declCls]->display();
        $msg = \ltrim($decl, '\\') . '::$' . $p . ' of type ' . \str_replace(['?\\', '|\\'], ['?', '|'], \ltrim($h, '\\'));
        if (!isset($msgs[$msg])) { $msgs[$msg] = \count($msgs); }
        $mi = $msgs[$msg];
        return $bits | ($ei << 9);
    }

    /**
     * The checks {@see unserHintCode} encodes: `__mc_unser_bad($v, $c)` on the store path, `__mc_unser_fix` (int to
     * float, else php's TypeError with text `$mi`) only when it answers true.
     * @param array<string, int> $msgs
     * @param array<string, int> $sets
     */
    private function unserCheckSrc(array $msgs, array $sets): string
    {
        $isCls = '';
        foreach ($sets as $set => $i) {
            $isCls .= '  if ($e === ' . (string)$i . ') { return $v instanceof \\' . \str_replace('|', ' || $v instanceof \\', $set) . "; }\n";
        }
        $m = [];
        foreach ($msgs as $s => $_) { $m[] = "'" . \addcslashes($s, "'\\") . "'"; }
        return "function __mc_unser_bad(mixed \$v, int \$c): bool {\n"
            . "  if (is_int(\$v)) { return (\$c & 8) === 0; }\n"
            . "  if (is_string(\$v)) { return (\$c & 32) === 0; }\n"
            . "  if (is_float(\$v)) { return (\$c & 16) === 0; }\n"
            . "  if (is_null(\$v)) { return (\$c & 1) === 0; }\n"
            . "  if (is_bool(\$v)) { return (\$c & (\$v ? 4 : 2)) === 0; }\n"
            . "  if (is_array(\$v)) { return (\$c & 64) === 0; }\n"
            . "  if ((\$c & 128) !== 0) { return false; }\n"
            . "  return !__mc_unser_is_cls(\$v, (\$c >> 9) & 8388607);\n}\n"
            . "function __mc_unser_is_cls(mixed \$v, int \$e): bool {\n" . $isCls . "  return false;\n}\n"
            . "function __mc_unser_fix(mixed \$v, int \$c, int \$mi): mixed {\n"
            . "  if (\$mi < 0) { return \$v; }\n"
            . "  if (is_int(\$v) && (\$c & 256) !== 0) { return (float)\$v; }\n"
            . "  static \$m = [" . \implode(', ', $m) . "];\n"
            // (not get_debug_type: natively that roots the resource prelude)
            . "  \$t = is_bool(\$v) ? (\$v ? 'true' : 'false') : (is_int(\$v) ? 'int' : (is_float(\$v) ? 'float' : (is_string(\$v) ? 'string' : (is_array(\$v) ? 'array' : (is_null(\$v) ? 'null' : get_class(\$v))))));\n"
            . "  throw new \\TypeError('Cannot assign ' . \$t . ' to property ' . \$m[\$mi]);\n}\n";
    }

    /**
     * @param Node[] $mainStmts
     * @return Node[]
     */
    private function injectCliSuperglobals(array $mainStmts): array
    {
        $readArgv = false; $readArgc = false;
        $setArgv = false; $setArgc = false;
        foreach ($mainStmts as $s) {
            if ($this->nodeReadsLocal($s, 'argv')) { $readArgv = true; }
            if ($this->nodeReadsLocal($s, 'argc')) { $readArgc = true; }
            if ($this->nodeWritesLocal($s, 'argv')) { $setArgv = true; }
            if ($this->nodeWritesLocal($s, 'argc')) { $setArgc = true; }
        }
        $pre = [];
        if ($readArgv && !$setArgv) {
            $pre[] = new StoreLocal(
                'argv',
                new Call('__mc_argv', [], Type::vec(Type::string_())),
                Type::vec(Type::string_()),
            );
        }
        if ($readArgc && !$setArgc) {
            $pre[] = new StoreLocal(
                'argc',
                new Call('__mir_argc', [], Type::int_()),
                Type::int_(),
            );
        }
        if ($pre === []) { return $mainStmts; }
        foreach ($mainStmts as $s) { $pre[] = $s; }
        return $pre;
    }

    /**
     * PHP predefined constants → a literal node, or null if `$name` is not a
     * known predefined. Covers the broadly-used core / math / flag families
     * (php.net/reserved.constants, math.constants, string.constants); values
     * are baked at compile time. INF/NAN ride a FloatConst (EmitLlvm emits the
     * exact bit pattern). User constants (define()) are handled separately.
     */
    private function predefinedConstant(string $name): ?Node
    {
        // PHP_INT_MAX/MIN are written out (too wide for some literal paths).
        if ($name === 'PHP_INT_MAX') { return new IntConst(9223372036854775807, Type::int_()); }
        if ($name === 'PHP_INT_MIN') { return new IntConst(-9223372036854775807 - 1, Type::int_()); }
        if ($name === 'INF') { return new FloatConst(\INF, Type::float_()); }
        if ($name === 'NAN') { return new FloatConst(\NAN, Type::float_()); }
        // Standard CLI stream resources. The `__mir_std*` builtins still load the
        // platform FILE* global (so fwrite(STDOUT, …) shares echo's buffer), but
        // the CONSTANT is a \Resource like every other handle — the f* family is
        // typed \Resource and would otherwise reject STDOUT. __mc_std_res caches
        // one per stream, so `STDOUT === STDOUT` and the ids stay stable.
        // The FILE* comes from the `__mir_std*` BUILTIN, emitted HERE at the
        // mention — it must not be called from the stdlib. Resolving those
        // globals needs host_os() (glibc `stdin` vs Apple `__stdinp`), and the
        // emitter only runs it when a program uses a stream; the compiler's own
        // src/ never does, which is what keeps the Zend cold-seed alive (see
        // EmitLlvmModule's needsStdStreams block). A stdlib fn that mentioned
        // them would make src/ itself use a stream and kill the bootstrap.
        if ($name === 'STDIN')  { return $this->stdStreamNode(0); }
        if ($name === 'STDOUT') { return $this->stdStreamNode(1); }
        if ($name === 'STDERR') { return $this->stdStreamNode(2); }
        // A runtime read, not a fold: a compat Http\Server flips the process to
        // 'cli-server' once it serves (php_sapi_name() in the stdlib).
        if ($name === 'PHP_SAPI') { return new Call('php_sapi_name', [], Type::string_()); }

        return $this->preludeConstInt($name);
    }

    /**
     * The cached `\Resource` for standard stream `$which` (0 in, 1 out, 2 err).
     * The FILE* comes from the `__mir_std*` builtin emitted right here, at the
     * mention — see the note above on why it must not come from the stdlib.
     */
    private function stdStreamNode(int $which): Node
    {
        $builtin = '__mir_stderr';
        if ($which === 0) { $builtin = '__mir_stdin'; }
        elseif ($which === 1) { $builtin = '__mir_stdout'; }
        return new Call(
            '__mc_std_res',
            [
                new IntConst($which, Type::int_()),
                new Call($builtin, [], Type::obj('Ffi\\Ptr')),
            ],
            Type::obj('Resource'),
        );
    }

    /**
     * `php://stdout` / `php://output` / `php://stderr` / `php://stdin` (any
     * case) → the standard-stream resource, so `fopen()` on the literal every
     * console app uses answers the same handle the constant does. Null for any
     * other target, which leaves the stdlib's fopen to handle it.
     *
     * ⚠ `php://output` is NOT `php://stdout`, though this folded both to fd 1
     * until output buffering existed. php sends php://output through the output
     * layer — so ob_start() captures it — and php://stdout straight to fd 1,
     * where it is not captured. One node each.
     */
    private function stdStreamResource(string $target): ?Node
    {
        $t = \strtolower($target);
        if ($t === 'php://stdin')  { return $this->stdStreamNode(0); }
        if ($t === 'php://stdout') { return $this->stdStreamNode(1); }
        if ($t === 'php://stderr') { return $this->stdStreamNode(2); }
        if ($t === 'php://output') {
            return new Call('__mc_output_res', [], Type::obj('Resource'));
        }
        return null;
    }

    /**
     * ext/tokenizer's 154 `T_*` ids, kept OUT of the `$ints` literal below: that
     * array is rebuilt on every constant lookup in the program, and a token
     * table is both large and reachable from a two-byte prefix test. Values are
     * generated from Zend, never typed — {@see TokenizerConsts}.
     */
    private function tokenConstInt(string $name): ?Node
    {
        $ints = TokenizerConsts::ints();
        if (!isset($ints[$name])) { return null; }
        return new IntConst($ints[$name], Type::int_());
    }

    private function preludeConstInt(string $name): ?Node
    {
        if ($name === 'TOKEN_PARSE'
            || (\strlen($name) > 2 && $name[0] === 'T' && $name[1] === '_')) {
            $tok = $this->tokenConstInt($name);
            if ($tok !== null) { return $tok; }
        }

        $ints = [
            // string padding
            'STR_PAD_RIGHT' => 1, 'STR_PAD_LEFT' => 0, 'STR_PAD_BOTH' => 2,
            // sort flags
            // ext/hash: the only flag php defines for hash_init().
            'HASH_HMAC' => 1,
            // ext/hash mhash ids, crypt() and password_* integers.
            'MHASH_CRC32' => 0,
            'MHASH_MD5' => 1,
            'MHASH_SHA1' => 2,
            'MHASH_HAVAL256' => 3,
            'MHASH_RIPEMD160' => 5,
            'MHASH_TIGER' => 7,
            'MHASH_GOST' => 8,
            'MHASH_CRC32B' => 9,
            'MHASH_HAVAL224' => 10,
            'MHASH_HAVAL192' => 11,
            'MHASH_HAVAL160' => 12,
            'MHASH_HAVAL128' => 13,
            'MHASH_TIGER128' => 14,
            'MHASH_TIGER160' => 15,
            'MHASH_MD4' => 16,
            'MHASH_SHA256' => 17,
            'MHASH_ADLER32' => 18,
            'MHASH_SHA224' => 19,
            'MHASH_SHA512' => 20,
            'MHASH_SHA384' => 21,
            'MHASH_WHIRLPOOL' => 22,
            'MHASH_RIPEMD128' => 23,
            'MHASH_RIPEMD256' => 24,
            'MHASH_RIPEMD320' => 25,
            'MHASH_SNEFRU256' => 27,
            'MHASH_MD2' => 28,
            'MHASH_FNV132' => 29,
            'MHASH_FNV1A32' => 30,
            'MHASH_FNV164' => 31,
            'MHASH_FNV1A64' => 32,
            'MHASH_JOAAT' => 33,
            'MHASH_CRC32C' => 34,
            'MHASH_MURMUR3A' => 35,
            'MHASH_MURMUR3C' => 36,
            'MHASH_MURMUR3F' => 37,
            'MHASH_XXH32' => 38,
            'MHASH_XXH64' => 39,
            'MHASH_XXH3' => 40,
            'MHASH_XXH128' => 41,
            'PKCS7_TEXT' => 1,
            'PKCS7_NOCERTS' => 2,
            'PKCS7_NOSIGS' => 4,
            'PKCS7_NOCHAIN' => 8,
            'PKCS7_NOINTERN' => 16,
            'PKCS7_NOVERIFY' => 32,
            'PKCS7_DETACHED' => 64,
            'PKCS7_BINARY' => 128,
            'PKCS7_NOATTR' => 256,
            'PKCS7_NOSMIMECAP' => 512,
            'PKCS7_NOOLDMIMETYPE' => 1024,
            'PKCS7_CRLFEOL' => 2048,
            'PKCS7_NOCRL' => 8192,
            'PKCS7_NO_DUAL_CONTENT' => 65536,
            'OPENSSL_CIPHER_RC2_40' => 0,
            'OPENSSL_CIPHER_RC2_128' => 1,
            'OPENSSL_CIPHER_RC2_64' => 2,
            'OPENSSL_CIPHER_DES' => 3,
            'OPENSSL_CIPHER_3DES' => 4,
            'OPENSSL_CIPHER_AES_128_CBC' => 5,
            'OPENSSL_CIPHER_AES_192_CBC' => 6,
            'OPENSSL_CIPHER_AES_256_CBC' => 7,
            'OPENSSL_CMS_TEXT' => 1,
            'OPENSSL_CMS_NOCERTS' => 2,
            'OPENSSL_CMS_NOSIGS' => 12,
            'OPENSSL_CMS_NOINTERN' => 16,
            'OPENSSL_CMS_NOVERIFY' => 32,
            'OPENSSL_CMS_DETACHED' => 64,
            'OPENSSL_CMS_BINARY' => 128,
            'OPENSSL_CMS_NOATTR' => 256,
            'OPENSSL_CMS_OLDMIMETYPE' => 1024,
            'OPENSSL_RAW_DATA' => 1,
            'OPENSSL_ZERO_PADDING' => 2,
            'OPENSSL_DONT_ZERO_PAD_KEY' => 4,
            'OPENSSL_ALGO_SHA1' => 1,
            'OPENSSL_ALGO_MD5' => 2,
            'OPENSSL_ALGO_MD4' => 3,
            'OPENSSL_ALGO_SHA224' => 6,
            'OPENSSL_ALGO_SHA256' => 7,
            'OPENSSL_ALGO_SHA384' => 8,
            'OPENSSL_ALGO_SHA512' => 9,
            'OPENSSL_ALGO_RMD160' => 10,
            'OPENSSL_PKCS1_PADDING' => 1,
            'OPENSSL_NO_PADDING' => 3,
            'OPENSSL_PKCS1_OAEP_PADDING' => 4,
            'OPENSSL_PKCS1_PSS_PADDING' => 6,
            'OPENSSL_RSA_PSS_SALTLEN_DIGEST' => -1,
            'OPENSSL_RSA_PSS_SALTLEN_AUTO' => -2,
            'OPENSSL_RSA_PSS_SALTLEN_MAX' => -3,
            'OPENSSL_KEYTYPE_RSA' => 0,
            'OPENSSL_KEYTYPE_DSA' => 1,
            'OPENSSL_KEYTYPE_DH' => 2,
            'OPENSSL_KEYTYPE_EC' => 3,
            'OPENSSL_KEYTYPE_X25519' => 4,
            'OPENSSL_KEYTYPE_ED25519' => 5,
            'OPENSSL_KEYTYPE_X448' => 6,
            'OPENSSL_KEYTYPE_ED448' => 7,
            'X509_PURPOSE_SSL_CLIENT' => 1,
            'X509_PURPOSE_SSL_SERVER' => 2,
            'X509_PURPOSE_NS_SSL_SERVER' => 3,
            'X509_PURPOSE_SMIME_SIGN' => 4,
            'X509_PURPOSE_SMIME_ENCRYPT' => 5,
            'X509_PURPOSE_CRL_SIGN' => 6,
            'X509_PURPOSE_ANY' => 7,
            'X509_PURPOSE_OCSP_HELPER' => 8,
            'X509_PURPOSE_TIMESTAMP_SIGN' => 9,
            'OPENSSL_ENCODING_DER' => 0,
            'OPENSSL_ENCODING_SMIME' => 1,
            'OPENSSL_ENCODING_PEM' => 2,
            'PASSWORD_BCRYPT_DEFAULT_COST' => 12, 'CRYPT_SALT_LENGTH' => 123, 'CRYPT_STD_DES' => 1,
            'CRYPT_EXT_DES' => 1, 'CRYPT_MD5' => 1, 'CRYPT_BLOWFISH' => 1, 'CRYPT_SHA256' => 1,
            'CRYPT_SHA512' => 1, 'PASSWORD_ARGON2_DEFAULT_MEMORY_COST' => 65536,
            'PASSWORD_ARGON2_DEFAULT_TIME_COST' => 4, 'PASSWORD_ARGON2_DEFAULT_THREADS' => 1,
            // ext/random: the mt_srand() engine variants.
            'MT_RAND_MT19937' => 0, 'MT_RAND_PHP' => 1,
            // ext/zlib: the container a gz* function wraps its DEFLATE stream in.
            'ZLIB_ENCODING_RAW' => -15, 'ZLIB_ENCODING_DEFLATE' => 15,
            'ZLIB_ENCODING_GZIP' => 31,
            // ext/zlib: deflate_add() flush modes, deflate_init() strategies, zlib status codes.
            'ZLIB_NO_FLUSH' => 0, 'ZLIB_PARTIAL_FLUSH' => 1, 'ZLIB_SYNC_FLUSH' => 2,
            'ZLIB_FULL_FLUSH' => 3, 'ZLIB_FINISH' => 4, 'ZLIB_BLOCK' => 5,
            'ZLIB_DEFAULT_STRATEGY' => 0, 'ZLIB_FILTERED' => 1, 'ZLIB_HUFFMAN_ONLY' => 2,
            'ZLIB_RLE' => 3, 'ZLIB_FIXED' => 4,
            'ZLIB_OK' => 0, 'ZLIB_STREAM_END' => 1, 'ZLIB_NEED_DICT' => 2, 'ZLIB_ERRNO' => -1,
            'ZLIB_STREAM_ERROR' => -2, 'ZLIB_DATA_ERROR' => -3, 'ZLIB_MEM_ERROR' => -4,
            'ZLIB_BUF_ERROR' => -5, 'ZLIB_VERSION_ERROR' => -6,
            // getimagesize()s format tags. In ext/standard, not GD.
            'IMAGETYPE_UNKNOWN' => 0, 'IMAGETYPE_GIF' => 1, 'IMAGETYPE_JPEG' => 2,
            'IMAGETYPE_PNG' => 3, 'IMAGETYPE_SWF' => 4, 'IMAGETYPE_PSD' => 5,
            'IMAGETYPE_BMP' => 6, 'IMAGETYPE_TIFF_II' => 7, 'IMAGETYPE_TIFF_MM' => 8,
            'IMAGETYPE_JPC' => 9, 'IMAGETYPE_JPEG2000' => 9, 'IMAGETYPE_JP2' => 10,
            'IMAGETYPE_JPX' => 11, 'IMAGETYPE_JB2' => 12, 'IMAGETYPE_SWC' => 13,
            'IMAGETYPE_IFF' => 14, 'IMAGETYPE_WBMP' => 15, 'IMAGETYPE_XBM' => 16,
            'IMAGETYPE_ICO' => 17, 'IMAGETYPE_WEBP' => 18, 'IMAGETYPE_AVIF' => 19,
            'IMAGETYPE_COUNT' => 20,
            'SORT_REGULAR' => 0, 'SORT_NUMERIC' => 1, 'SORT_STRING' => 2,
            'SORT_DESC' => 3, 'SORT_ASC' => 4, 'SORT_LOCALE_STRING' => 5,
            'SORT_NATURAL' => 6, 'SORT_FLAG_CASE' => 8,
            // count / array_filter
            'COUNT_NORMAL' => 0, 'COUNT_RECURSIVE' => 1, 'CASE_LOWER' => 0, 'CASE_UPPER' => 1,
            'ARRAY_FILTER_USE_VALUE' => 0, 'ARRAY_FILTER_USE_KEY' => 2, 'ARRAY_FILTER_USE_BOTH' => 1,
            'EXTR_OVERWRITE' => 0, 'EXTR_SKIP' => 1, 'EXTR_PREFIX_SAME' => 2, 'EXTR_PREFIX_ALL' => 3,
            'EXTR_PREFIX_INVALID' => 4, 'EXTR_PREFIX_IF_EXISTS' => 5, 'EXTR_IF_EXISTS' => 6,
            'EXTR_REFS' => 256,
            // round modes
            'PHP_ROUND_HALF_UP' => 1, 'PHP_ROUND_HALF_DOWN' => 2,
            'PHP_ROUND_HALF_EVEN' => 3, 'PHP_ROUND_HALF_ODD' => 4,
            'DEBUG_BACKTRACE_PROVIDE_OBJECT' => 1, 'DEBUG_BACKTRACE_IGNORE_ARGS' => 2,
            // error reporting levels
            'E_ERROR' => 1, 'E_WARNING' => 2, 'E_PARSE' => 4, 'E_NOTICE' => 8,
            'E_CORE_ERROR' => 16, 'E_CORE_WARNING' => 32, 'E_COMPILE_ERROR' => 64,
            'E_COMPILE_WARNING' => 128, 'E_USER_ERROR' => 256, 'E_USER_WARNING' => 512,
            'E_USER_NOTICE' => 1024, 'E_STRICT' => 2048, 'E_RECOVERABLE_ERROR' => 4096,
            'E_DEPRECATED' => 8192, 'E_USER_DEPRECATED' => 16384, 'E_ALL' => 30719,
            'INI_USER' => 1, 'INI_PERDIR' => 2, 'INI_SYSTEM' => 4, 'INI_ALL' => 7,
            'DEBUG_BACKTRACE_PROVIDE_OBJECT' => 1, 'DEBUG_BACKTRACE_IGNORE_ARGS' => 2,
            'UPLOAD_ERR_OK' => 0, 'UPLOAD_ERR_INI_SIZE' => 1, 'UPLOAD_ERR_FORM_SIZE' => 2,
            'UPLOAD_ERR_PARTIAL' => 3, 'UPLOAD_ERR_NO_FILE' => 4, 'UPLOAD_ERR_NO_TMP_DIR' => 6,
            'UPLOAD_ERR_CANT_WRITE' => 7, 'UPLOAD_ERR_EXTENSION' => 8,
            // php core ints
            'PHP_INT_SIZE' => 8, 'PHP_VERSION_ID' => 80601, 'PHP_MAJOR_VERSION' => 8,
            'PHP_MINOR_VERSION' => 6, 'PHP_RELEASE_VERSION' => 1, 'PHP_FLOAT_DIG' => 15,
            'PHP_ZTS' => 0, 'PHP_DEBUG' => 0, 'PHP_MAXPATHLEN' => 1024,
            // json flags
            'JSON_HEX_TAG' => 1, 'JSON_HEX_AMP' => 2, 'JSON_HEX_APOS' => 4,
            'JSON_HEX_QUOT' => 8, 'JSON_FORCE_OBJECT' => 16, 'JSON_NUMERIC_CHECK' => 32,
            'JSON_UNESCAPED_SLASHES' => 64, 'JSON_PRETTY_PRINT' => 128,
            'JSON_UNESCAPED_UNICODE' => 256, 'JSON_PARTIAL_OUTPUT_ON_ERROR' => 512,
            'JSON_UNESCAPED_LINE_TERMINATORS' => 2048,
            'JSON_PRESERVE_ZERO_FRACTION' => 1024, 'JSON_INVALID_UTF8_IGNORE' => 1048576,
            'JSON_INVALID_UTF8_SUBSTITUTE' => 2097152, 'JSON_THROW_ON_ERROR' => 4194304,
            'JSON_OBJECT_AS_ARRAY' => 1, 'JSON_BIGINT_AS_STRING' => 2, 'JSON_ERROR_NONE' => 0,
            'JSON_ERROR_DEPTH' => 1, 'JSON_ERROR_STATE_MISMATCH' => 2,
            'JSON_ERROR_CTRL_CHAR' => 3, 'JSON_ERROR_SYNTAX' => 4, 'JSON_ERROR_UTF8' => 5,
            'JSON_ERROR_RECURSION' => 6, 'JSON_ERROR_INF_OR_NAN' => 7,
            'JSON_ERROR_UNSUPPORTED_TYPE' => 8, 'JSON_ERROR_INVALID_PROPERTY_NAME' => 9,
            'JSON_ERROR_UTF16' => 10, 'JSON_ERROR_NON_BACKED_ENUM' => 11,
            // preg flags
            'PREG_PATTERN_ORDER' => 1, 'PREG_SET_ORDER' => 2, 'PREG_OFFSET_CAPTURE' => 256,
            'PREG_UNMATCHED_AS_NULL' => 512, 'PREG_SPLIT_NO_EMPTY' => 1,
            'PREG_SPLIT_DELIM_CAPTURE' => 2, 'PREG_SPLIT_OFFSET_CAPTURE' => 4,
            'PREG_GREP_INVERT' => 1,
            // preg_last_error() codes
            'PREG_NO_ERROR' => 0, 'PREG_INTERNAL_ERROR' => 1,
            'PREG_BACKTRACK_LIMIT_ERROR' => 2, 'PREG_RECURSION_LIMIT_ERROR' => 3,
            'PREG_BAD_UTF8_ERROR' => 4, 'PREG_BAD_UTF8_OFFSET_ERROR' => 5,
            'PREG_JIT_STACKLIMIT_ERROR' => 6,
            // htmlspecialchars / entities
            'ENT_NOQUOTES' => 0, 'ENT_COMPAT' => 2, 'ENT_QUOTES' => 3,
            'ENT_IGNORE' => 4, 'ENT_SUBSTITUTE' => 8, 'ENT_DISALLOWED' => 128,
            'HTML_SPECIALCHARS' => 0, 'HTML_ENTITIES' => 1,
            'ENT_HTML401' => 0, 'ENT_XML1' => 16, 'ENT_XHTML' => 32, 'ENT_HTML5' => 48,
            // filesystem: fseek whence + file_put_contents / flock flags
            'SEEK_SET' => 0, 'SEEK_CUR' => 1, 'SEEK_END' => 2,
            'FILE_USE_INCLUDE_PATH' => 1, 'FILE_APPEND' => 8,
            'FILE_IGNORE_NEW_LINES' => 2, 'FILE_SKIP_EMPTY_LINES' => 4, 'FILE_NO_DEFAULT_CONTEXT' => 16,
            // PHP's LOCK_* are PHP's own values, not the OS's — flock() translates.
            'LOCK_SH' => 1, 'LOCK_EX' => 2, 'LOCK_UN' => 3, 'LOCK_NB' => 4,
            'SCANDIR_SORT_ASCENDING' => 0, 'SCANDIR_SORT_DESCENDING' => 1,
            'SCANDIR_SORT_NONE' => 2,
            // syslog(): priorities, facilities and openlog() options — the same
            // numbers on Linux and Darwin, passed straight to libc.
            'LOG_EMERG' => 0, 'LOG_ALERT' => 1, 'LOG_CRIT' => 2, 'LOG_ERR' => 3,
            'LOG_WARNING' => 4, 'LOG_NOTICE' => 5, 'LOG_INFO' => 6, 'LOG_DEBUG' => 7,
            'LOG_KERN' => 0, 'LOG_USER' => 8, 'LOG_MAIL' => 16, 'LOG_DAEMON' => 24,
            'LOG_AUTH' => 32, 'LOG_SYSLOG' => 40, 'LOG_LPR' => 48, 'LOG_NEWS' => 56,
            'LOG_UUCP' => 64, 'LOG_CRON' => 72, 'LOG_AUTHPRIV' => 80,
            'LOG_LOCAL0' => 128, 'LOG_LOCAL1' => 136, 'LOG_LOCAL2' => 144, 'LOG_LOCAL3' => 152,
            'LOG_LOCAL4' => 160, 'LOG_LOCAL5' => 168, 'LOG_LOCAL6' => 176, 'LOG_LOCAL7' => 184,
            'LOG_PID' => 1, 'LOG_CONS' => 2, 'LOG_ODELAY' => 4, 'LOG_NDELAY' => 8,
            'LOG_NOWAIT' => 16, 'LOG_PERROR' => 32,
            // ob_start() handler phases + flags. START is set on the FIRST
            // handler call for a buffer, so a first ob_end_flush() sees 9 and a
            // flush after one already happened sees 8 — {@see prelude/ob.php}.
            'PHP_OUTPUT_HANDLER_START' => 1, 'PHP_OUTPUT_HANDLER_WRITE' => 0,
            'PHP_OUTPUT_HANDLER_FLUSH' => 4, 'PHP_OUTPUT_HANDLER_CLEAN' => 2,
            'PHP_OUTPUT_HANDLER_FINAL' => 8, 'PHP_OUTPUT_HANDLER_CONT' => 0,
            'PHP_OUTPUT_HANDLER_END' => 8,
            'PHP_OUTPUT_HANDLER_CLEANABLE' => 16, 'PHP_OUTPUT_HANDLER_FLUSHABLE' => 32,
            'PHP_OUTPUT_HANDLER_REMOVABLE' => 64, 'PHP_OUTPUT_HANDLER_STDFLAGS' => 112,
            // parse_ini_* scanner modes
            'INI_SCANNER_NORMAL' => 0, 'INI_SCANNER_RAW' => 1, 'INI_SCANNER_TYPED' => 2,
            // stream_socket_server / _client flags — php's own values. A udp://
            // server passes STREAM_SERVER_BIND alone (listen is stream-only).
            'STREAM_SERVER_BIND' => 4, 'STREAM_SERVER_LISTEN' => 8,
            'STREAM_CLIENT_CONNECT' => 4, 'STREAM_CLIENT_ASYNC_CONNECT' => 2,
            'STREAM_CLIENT_PERSISTENT' => 1,
            // stream_socket_shutdown $how — php's values, equal to SHUT_RD/WR/RDWR on both hosts.
            'STREAM_CRYPTO_STATUS_NONE' => 0, 'STREAM_CRYPTO_STATUS_WANT_READ' => 1,
            'STREAM_CRYPTO_STATUS_WANT_WRITE' => 2,
            'STREAM_SHUT_RD' => 0, 'STREAM_SHUT_WR' => 1, 'STREAM_SHUT_RDWR' => 2,
            // stream_socket_enable_crypto methods — php's values; bit 0 selects
            // CLIENT (1) vs SERVER (0). TLS_* is the version-agnostic combination.
            'STREAM_CRYPTO_METHOD_ANY_CLIENT' => 127, 'STREAM_CRYPTO_METHOD_ANY_SERVER' => 126,
            'STREAM_CRYPTO_METHOD_TLS_CLIENT' => 121, 'STREAM_CRYPTO_METHOD_TLS_SERVER' => 120,
            'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT' => 33, 'STREAM_CRYPTO_METHOD_TLSv1_2_SERVER' => 32,
            'STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT' => 65, 'STREAM_CRYPTO_METHOD_TLSv1_3_SERVER' => 64,
            'STREAM_CRYPTO_PROTO_TLSv1_2' => 16, 'STREAM_CRYPTO_PROTO_TLSv1_3' => 32,
            // dns_get_record type bitmask — php's OWN values (not the wire QTYPEs;
            // the resolver maps them). Host-invariant.
            'DNS_A' => 1, 'DNS_NS' => 2, 'DNS_CNAME' => 16, 'DNS_SOA' => 32,
            'DNS_PTR' => 2048, 'DNS_HINFO' => 4096, 'DNS_CAA' => 8192, 'DNS_MX' => 16384,
            'DNS_TXT' => 32768, 'DNS_A6' => 16777216, 'DNS_SRV' => 33554432,
            'DNS_NAPTR' => 67108864, 'DNS_AAAA' => 134217728, 'DNS_ANY' => 268435456,
            'DNS_ALL' => 268435455,
            // stream_socket_pair domain/type/proto — host-INVARIANT AF_/SOCK_/IPPROTO_
            // values (STREAM_PF_INET6 is host-divergent, folded below with AF_INET6).
            'STREAM_PF_INET' => 2, 'STREAM_PF_UNIX' => 1,
            'STREAM_SOCK_STREAM' => 1, 'STREAM_SOCK_DGRAM' => 2, 'STREAM_SOCK_RAW' => 3,
            'STREAM_IPPROTO_IP' => 0, 'STREAM_IPPROTO_TCP' => 6, 'STREAM_IPPROTO_UDP' => 17,
            'STREAM_IPPROTO_ICMP' => 1, 'STREAM_IPPROTO_RAW' => 255,
            // glob: php's OWN values, not the host's (php has carried its own
            // glob since 8.3) — GLOB_NOESCAPE is 0x1000 where Darwin's header
            // says 0x2000, and no libc has GLOB_ONLYDIR = 0x40000000. Host
            // independent, hence a plain entry here and not a host_os() probe.
            'GLOB_ERR' => 0x0004, 'GLOB_MARK' => 0x0008,
            'GLOB_NOCHECK' => 0x0010, 'GLOB_NOSORT' => 0x0020,
            'GLOB_BRACE' => 0x0080, 'GLOB_NOESCAPE' => 0x1000,
            'GLOB_ONLYDIR' => 0x40000000, 'GLOB_AVAILABLE_FLAGS' => 0x400010bc,
            'PATHINFO_DIRNAME' => 1, 'PATHINFO_BASENAME' => 2,
            'PATHINFO_EXTENSION' => 4, 'PATHINFO_FILENAME' => 8, 'PATHINFO_ALL' => 15,
            // parse_url() component selectors + http_build_query() encodings.
            'PHP_URL_SCHEME' => 0, 'PHP_URL_HOST' => 1, 'PHP_URL_PORT' => 2,
            'PHP_URL_USER' => 3, 'PHP_URL_PASS' => 4, 'PHP_URL_PATH' => 5,
            'PHP_URL_QUERY' => 6, 'PHP_URL_FRAGMENT' => 7,
            'PHP_QUERY_RFC1738' => 1, 'PHP_QUERY_RFC3986' => 2,
            // ext/sockets — host-INVARIANT constants (MEASURED identical on Darwin
            // and Linux, tools/docker/PROBE_RESULTS.md). The host-DIVERGENT ones
            // (AF_INET6, SOL_SOCKET, SO_*, the split MSG_*, SOCKET_E*) resolve
            // against the build host in the fold below, like PHP_OS/FNM_*.
            'AF_UNSPEC' => 0, 'AF_INET' => 2, 'AF_UNIX' => 1, 'PF_INET' => 2,
            'PF_UNIX' => 1, 'PF_UNSPEC' => 0,
            'SOCK_STREAM' => 1, 'SOCK_DGRAM' => 2, 'SOCK_RAW' => 3,
            'SOCK_SEQPACKET' => 5, 'SOCK_RDM' => 4,
            'IPPROTO_IP' => 0, 'IPPROTO_ICMP' => 1, 'IPPROTO_TCP' => 6,
            'IPPROTO_UDP' => 17, 'IPPROTO_IPV6' => 41, 'IPPROTO_RAW' => 255,
            'SOL_TCP' => 6, 'SOL_UDP' => 17,
            'TCP_NODELAY' => 1, 'SOMAXCONN' => 128,
            'SHUT_RD' => 0, 'SHUT_WR' => 1, 'SHUT_RDWR' => 2,
            'SCM_RIGHTS' => 1,   // ancillary fd passing — 1 on both hosts
            'MSG_OOB' => 1, 'MSG_PEEK' => 2, 'MSG_DONTROUTE' => 4, 'MSG_EOR' => 8,
            'PHP_NORMAL_READ' => 1, 'PHP_BINARY_READ' => 2,
            'AI_PASSIVE' => 1, 'AI_CANONNAME' => 2, 'AI_NUMERICHOST' => 4,
            // ext-filter — php's OWN constant values (host-invariant). filter_var
            // uses the *_VALIDATE_* / *_DEFAULT filter ids + the NULL_ON_FAILURE
            // and numeric flags.
            'INPUT_POST' => 0, 'INPUT_GET' => 1, 'INPUT_COOKIE' => 2,
            'INPUT_SERVER' => 5, 'INPUT_ENV' => 4,
            'FILTER_DEFAULT' => 516, 'FILTER_UNSAFE_RAW' => 516,
            'FILTER_FLAG_NONE' => 0, 'FILTER_CALLBACK' => 1024,
            'FILTER_VALIDATE_INT' => 257, 'FILTER_VALIDATE_BOOLEAN' => 258,
            'FILTER_VALIDATE_BOOL' => 258, 'FILTER_VALIDATE_FLOAT' => 259,
            'FILTER_VALIDATE_REGEXP' => 272, 'FILTER_VALIDATE_DOMAIN' => 277,
            'FILTER_VALIDATE_URL' => 273, 'FILTER_VALIDATE_EMAIL' => 274,
            'FILTER_VALIDATE_IP' => 275, 'FILTER_VALIDATE_MAC' => 276,
            'FILTER_SANITIZE_ENCODED' => 514, 'FILTER_SANITIZE_SPECIAL_CHARS' => 515,
            'FILTER_SANITIZE_FULL_SPECIAL_CHARS' => 522, 'FILTER_SANITIZE_EMAIL' => 517,
            'FILTER_SANITIZE_URL' => 518, 'FILTER_SANITIZE_NUMBER_INT' => 519,
            'FILTER_SANITIZE_NUMBER_FLOAT' => 520, 'FILTER_SANITIZE_ADD_SLASHES' => 523,
            'FILTER_REQUIRE_SCALAR' => 33554432, 'FILTER_REQUIRE_ARRAY' => 16777216,
            'FILTER_FORCE_ARRAY' => 67108864, 'FILTER_NULL_ON_FAILURE' => 134217728,
            'FILTER_FLAG_ALLOW_OCTAL' => 1, 'FILTER_FLAG_ALLOW_HEX' => 2,
            'FILTER_FLAG_STRIP_LOW' => 4, 'FILTER_FLAG_STRIP_HIGH' => 8,
            'FILTER_FLAG_ENCODE_LOW' => 16, 'FILTER_FLAG_ENCODE_HIGH' => 32,
            'FILTER_FLAG_ENCODE_AMP' => 64, 'FILTER_FLAG_ALLOW_FRACTION' => 4096,
            'FILTER_FLAG_ALLOW_THOUSAND' => 8192, 'FILTER_FLAG_ALLOW_SCIENTIFIC' => 16384,
            'FILTER_FLAG_IPV4' => 1048576, 'FILTER_FLAG_IPV6' => 2097152,
            'FILTER_FLAG_EMAIL_UNICODE' => 1048576, 'FILTER_FLAG_HOSTNAME' => 1048576,
            'FILTER_THROW_ON_FAILURE' => 268435456, 'FILTER_SANITIZE_STRING' => 513,
            'FILTER_SANITIZE_STRIPPED' => 513, 'FILTER_FLAG_STRIP_BACKTICK' => 512,
            'FILTER_FLAG_NO_ENCODE_QUOTES' => 128, 'FILTER_FLAG_EMPTY_STRING_NULL' => 256,
            'FILTER_FLAG_PATH_REQUIRED' => 262144, 'FILTER_FLAG_QUERY_REQUIRED' => 524288,
            'FILTER_FLAG_NO_RES_RANGE' => 4194304, 'FILTER_FLAG_NO_PRIV_RANGE' => 8388608,
            'FILTER_FLAG_GLOBAL_RANGE' => 536870912,
            // ext-intl grapheme_extract() type selector — php's own values
            // (host-invariant). The intl-grapheme polyfill defines these behind
            // `if (!defined(...))`, redundant once predefined here.
            'GRAPHEME_EXTR_COUNT' => 0, 'GRAPHEME_EXTR_MAXBYTES' => 1,
            'GRAPHEME_EXTR_MAXCHARS' => 2,
            // ext-mbstring case-conversion modes + the (deprecated) overload
            // selector — php's own values (host-invariant).
            'MB_CASE_UPPER' => 0, 'MB_CASE_LOWER' => 1, 'MB_CASE_TITLE' => 2,
            'MB_CASE_FOLD' => 3, 'MB_CASE_UPPER_SIMPLE' => 4,
            'MB_CASE_LOWER_SIMPLE' => 5, 'MB_CASE_TITLE_SIMPLE' => 6,
            'MB_CASE_FOLD_SIMPLE' => 7, 'MB_OVERLOAD_STRING' => 2,
            // Linked pcre2 version — taken from the build host's pcre2 (the
            // static lib manticore links). 10.44+ so intl-grapheme uses the `\X`
            // grapheme-cluster shorthand.
            'PCRE_VERSION_MAJOR' => 10, 'PCRE_VERSION_MINOR' => 47,
        ];
        if (isset($ints[$name])) { return new IntConst($ints[$name], Type::int_()); }

        $floats = [
            'M_PI' => 3.14159265358979323846, 'M_E' => 2.7182818284590452354,
            'M_SQRT2' => 1.41421356237309504880, 'M_SQRT1_2' => 0.70710678118654752440,
            'M_SQRT3' => 1.7320508075688772935, 'M_2_SQRTPI' => 1.12837916709551257390,
            'M_SQRTPI' => 1.77245385090551602729, 'M_1_PI' => 0.31830988618379067154,
            'M_2_PI' => 0.63661977236758134308, 'M_PI_2' => 1.57079632679489661923,
            'M_PI_4' => 0.78539816339744830962, 'M_LN2' => 0.69314718055994530942,
            'M_LN10' => 2.30258509299404568402, 'M_LOG2E' => 1.4426950408889634074,
            'M_LOG10E' => 0.43429448190325182765, 'M_EULER' => 0.57721566490153286061,
            'PHP_FLOAT_EPSILON' => 2.2204460492503131E-16,
            'PHP_FLOAT_MAX' => 1.7976931348623157E+308,
            'PHP_FLOAT_MIN' => 2.2250738585072014E-308,
        ];
        if (isset($floats[$name])) { return new FloatConst($floats[$name], Type::float_()); }

        $strs = [
            'PASSWORD_DEFAULT' => '2y', 'PASSWORD_BCRYPT' => '2y', 'PASSWORD_ARGON2I' => 'argon2i',
            'PASSWORD_ARGON2ID' => 'argon2id', 'PASSWORD_ARGON2_PROVIDER' => 'standard',
            'PHP_EOL' => "\n", 'DIRECTORY_SEPARATOR' => '/', 'PATH_SEPARATOR' => ':',
            'PHP_VERSION' => '8.6.1', 'PHP_EXTRA_VERSION' => '',
            'PCRE_VERSION' => '10.47 2025-10-21',
            'DATE_ATOM' => 'Y-m-d\\TH:i:sP', 'DATE_COOKIE' => 'l, d-M-Y H:i:s T',
            'DATE_ISO8601' => 'Y-m-d\\TH:i:sO', 'DATE_ISO8601_EXPANDED' => 'X-m-d\\TH:i:sP',
            'DATE_RFC822' => 'D, d M y H:i:s O', 'DATE_RFC850' => 'l, d-M-y H:i:s T',
            'DATE_RFC1036' => 'D, d M y H:i:s O', 'DATE_RFC1123' => 'D, d M Y H:i:s O',
            'DATE_RFC7231' => 'D, d M Y H:i:s \\G\\M\\T', 'DATE_RFC2822' => 'D, d M Y H:i:s O',
            'DATE_RFC3339' => 'Y-m-d\\TH:i:sP', 'DATE_RFC3339_EXTENDED' => 'Y-m-d\\TH:i:s.vP',
            'DATE_RSS' => 'D, d M Y H:i:s O', 'DATE_W3C' => 'Y-m-d\\TH:i:sP',
            // No PHP interpreter beside a compiled binary — the PhpExecutableFinder
            // path is unreachable in a manticore build. Empty keeps references
            // compiling; a program that actually spawns `php` would need a real value.
            'PHP_BINARY' => '', 'PHP_BINDIR' => '', 'PHP_PEAR_PHP_BIN' => '',
        ];
        if (isset($strs[$name])) { return new StringConst($strs[$name], Type::string_()); }

        // Host-target OS, detected at compile time via libc uname(2) — the
        // sysname ("Darwin" / "Linux") is both PHP_OS and PHP_OS_FAMILY for the
        // two supported targets, matching the interpreter on the build host.
        if ($name === 'PHP_OS' || $name === 'PHP_OS_FAMILY') {
            return new StringConst(\Manticore\compile_os_family(), Type::string_());
        }

        // fnmatch(3) flags. Unlike LOCK_*, php does NOT invent its own values
        // here — it exposes whatever the host's <fnmatch.h> says, and Darwin and
        // glibc disagree: FNM_NOESCAPE is 1 / FNM_PATHNAME is 2 on Darwin, and
        // the two are swapped on glibc. PERIOD/LEADING_DIR/CASEFOLD agree.
        // So these resolve against the build host, like PHP_OS above, and the
        // stdlib's fnmatch() passes the flags straight through to libc.
        //
        // Resolved HERE rather than in a plain table because host_os() cannot be
        // called from a path the stdlib itself walks: under the Zend seed the
        // libc bindings are empty stubs, so a compile-time host probe would kill
        // the cold bootstrap. Like PHP_OS, this stays safe only as long as no
        // stdlib source mentions an FNM_* name.
        if (\substr($name, 0, 4) === 'FNM_') {
            $isDarwin = \Manticore\compile_os_family() === 'Darwin';
            $fnm = [
                'FNM_NOESCAPE' => $isDarwin ? 1 : 2,
                'FNM_PATHNAME' => $isDarwin ? 2 : 1,
                'FNM_FILE_NAME' => $isDarwin ? 2 : 1,
                'FNM_PERIOD' => 4,
                'FNM_LEADING_DIR' => 8,
                'FNM_CASEFOLD' => 16,
                'FNM_NOMATCH' => 1,
            ];
            if (isset($fnm[$name])) { return new IntConst($fnm[$name], Type::int_()); }
        }

        // setlocale() category selectors — host-DIVERGENT: Darwin's <locale.h>
        // orders the categories differently from glibc. Resolved against the
        // build host like FNM_* / the socket constants below.
        if (\substr($name, 0, 3) === 'LC_') {
            $isDarwin = \Manticore\compile_os_family() === 'Darwin';
            $lc = [
                'LC_ALL' => $isDarwin ? 0 : 6,
                'LC_COLLATE' => $isDarwin ? 1 : 3,
                'LC_CTYPE' => $isDarwin ? 2 : 0,
                'LC_MONETARY' => $isDarwin ? 3 : 4,
                'LC_NUMERIC' => $isDarwin ? 4 : 1,
                'LC_TIME' => $isDarwin ? 5 : 2,
                'LC_MESSAGES' => $isDarwin ? 6 : 5,
            ];
            if (isset($lc[$name])) { return new IntConst($lc[$name], Type::int_()); }
        }

        // ext/posix resource limits. Host-exposed like FNM_* above (php reads the
        // host <sys/resource.h>; it does not invent these the way it does LOCK_*),
        // so they resolve against the build host — and no stdlib source may name
        // one: Stdlib/Pcntl.php uses the numeric __mc_rlimit_const() selector, whose
        // $which ORDER is the order of this table.
        //
        // MEASURED against each host's own php: CPU/FSIZE/DATA/STACK/CORE agree at
        // 0..4 and everything above diverges. INFINITY is what php reports, not what
        // the header says — Linux's RLIM_INFINITY is ~0UL, which php surfaces as
        // PHP_INT_MAX, and __mc_rlimit_get translates.
        if (\substr($name, 0, 13) === 'POSIX_RLIMIT_') {
            $isDarwin = \Manticore\compile_os_family() === 'Darwin';
            $rl = [
                'POSIX_RLIMIT_CPU' => 0,
                'POSIX_RLIMIT_FSIZE' => 1,
                'POSIX_RLIMIT_DATA' => 2,
                'POSIX_RLIMIT_STACK' => 3,
                'POSIX_RLIMIT_CORE' => 4,
                'POSIX_RLIMIT_RSS' => 5,
                'POSIX_RLIMIT_MEMLOCK' => $isDarwin ? 6 : 8,
                'POSIX_RLIMIT_NPROC' => $isDarwin ? 7 : 6,
                'POSIX_RLIMIT_NOFILE' => $isDarwin ? 8 : 7,
                'POSIX_RLIMIT_AS' => $isDarwin ? 5 : 9,
                // MEASURED, and the one value that cannot be guessed: php hands out
                // the host's raw RLIM_INFINITY, so this is PHP_INT_MAX on Darwin but
                // -1 (~0UL read as an i64) on glibc. Assuming PHP_INT_MAX everywhere
                // made the constant wrong on Linux while every test stayed green on
                // macOS.
                'POSIX_RLIMIT_INFINITY' => $isDarwin ? \PHP_INT_MAX : -1,
            ];
            if (isset($rl[$name])) { return new IntConst($rl[$name], Type::int_()); }
        }

        // ext/pcntl signal numbers + the wait/mask flags. Host-DIVERGENT, and
        // resolved here for the same reason as FNM_* / SO_* below: php exposes
        // the host's own <signal.h>, and a compile-time host probe must not be
        // reachable from a path the stdlib walks (the Zend seed has stub libc
        // bindings). So NO stdlib source may name these — Stdlib/Pcntl.php uses
        // the numeric __mc_sig_const() selector instead.
        //
        // MEASURED, not recalled: a C probe compiled and run on Darwin arm64, on
        // gcc:13 (glibc) and on alpine:3.20 (musl). The two Linux libcs agree on
        // every value; Darwin differs on eleven of them, and on the SIG_BLOCK
        // family — the classic silent-on-one-host bug if guessed.
        if (\substr($name, 0, 4) === 'SIG_' || \substr($name, 0, 3) === 'SIG'
            || $name === 'WNOHANG' || $name === 'WUNTRACED') {
            $isDarwin = \Manticore\compile_os_family() === 'Darwin';
            $sig = [
                // php's own handler sentinels, not the host's.
                'SIG_DFL' => 0, 'SIG_IGN' => 1, 'SIG_ERR' => -1,
                // how-argument to sigprocmask — DIFFERENT on the two hosts.
                'SIG_BLOCK' => $isDarwin ? 1 : 0,
                'SIG_UNBLOCK' => $isDarwin ? 2 : 1,
                'SIG_SETMASK' => $isDarwin ? 3 : 2,
                // Agreed by every host measured.
                'SIGHUP' => 1, 'SIGINT' => 2, 'SIGQUIT' => 3, 'SIGILL' => 4,
                'SIGTRAP' => 5, 'SIGABRT' => 6, 'SIGIOT' => 6, 'SIGFPE' => 8,
                'SIGKILL' => 9, 'SIGSEGV' => 11, 'SIGPIPE' => 13, 'SIGALRM' => 14,
                'SIGTERM' => 15, 'SIGTTIN' => 21, 'SIGTTOU' => 22, 'SIGXCPU' => 24,
                'SIGXFSZ' => 25, 'SIGVTALRM' => 26, 'SIGPROF' => 27, 'SIGWINCH' => 28,
                // Darwin / Linux disagree.
                'SIGBUS' => $isDarwin ? 10 : 7,
                'SIGUSR1' => $isDarwin ? 30 : 10,
                'SIGUSR2' => $isDarwin ? 31 : 12,
                'SIGCHLD' => $isDarwin ? 20 : 17,
                'SIGCLD' => $isDarwin ? 20 : 17,
                'SIGCONT' => $isDarwin ? 19 : 18,
                'SIGSTOP' => $isDarwin ? 17 : 19,
                'SIGTSTP' => $isDarwin ? 18 : 20,
                'SIGURG' => $isDarwin ? 16 : 23,
                'SIGSYS' => $isDarwin ? 12 : 31,
                'SIGIO' => $isDarwin ? 23 : 29,
                'SIGPOLL' => $isDarwin ? 23 : 29,
                'WNOHANG' => 1, 'WUNTRACED' => 2,
            ];
            // Host-only signals: php does not define the other host's either.
            if (!$isDarwin) {
                $sig['SIGPWR'] = 30;
                $sig['SIGSTKFLT'] = 16;
            } else {
                $sig['SIGEMT'] = 7;
                $sig['SIGINFO'] = 29;
            }
            if (isset($sig[$name])) { return new IntConst($sig[$name], Type::int_()); }
        }

        // ext/sockets — host-DIVERGENT constants. php exposes the host's own
        // <sys/socket.h> / errno values, and Darwin and Linux disagree on nearly
        // every one. Resolved against the build host like PHP_OS / FNM_* above,
        // and kept OUT of the plain table for the same reason: host_os() must not
        // be reachable from a path the stdlib itself walks (under the Zend seed the
        // libc bindings are empty stubs, so a compile-time host probe would kill the
        // cold bootstrap). So NO stdlib source may name these — Stdlib/Sockets.php
        // uses the numeric __mc_sock_const() runtime selector instead.
        // Values MEASURED: Darwin arm64 <sys/socket.h>/<sys/errno.h> vs Linux
        // asm-generic (glibc/musl, x86_64 + arm64 agree).
        if ($name === 'AF_INET6' || $name === 'PF_INET6' || $name === 'STREAM_PF_INET6'
            || $name === 'SOL_SOCKET'
            || \substr($name, 0, 3) === 'SO_' || \substr($name, 0, 4) === 'MSG_'
            || \substr($name, 0, 8) === 'SOCKET_E' || \substr($name, 0, 4) === 'EAI_' || $name === 'TCP_USER_TIMEOUT') {
            $isDarwin = \Manticore\compile_os_family() === 'Darwin';
            $sock = [
                // getaddrinfo(3) codes: positive on Darwin, negative on glibc.
                'EAI_BADFLAGS' => $isDarwin ? 3 : -1,
                'EAI_NONAME' => $isDarwin ? 8 : -2,
                'EAI_AGAIN' => $isDarwin ? 2 : -3,
                'EAI_FAIL' => $isDarwin ? 4 : -4,
                'EAI_NODATA' => $isDarwin ? 7 : -5,
                'EAI_FAMILY' => $isDarwin ? 5 : -6,
                'EAI_SOCKTYPE' => $isDarwin ? 10 : -7,
                'EAI_SERVICE' => $isDarwin ? 9 : -8,
                'EAI_ADDRFAMILY' => $isDarwin ? 1 : -9,
                'EAI_SYSTEM' => $isDarwin ? 11 : -11,
                'EAI_OVERFLOW' => $isDarwin ? 14 : -12,
                'AF_INET6' => $isDarwin ? 30 : 10,
                'PF_INET6' => $isDarwin ? 30 : 10,
                'STREAM_PF_INET6' => $isDarwin ? 30 : 10,
                'SOL_SOCKET' => $isDarwin ? 65535 : 1,
                'SO_DEBUG' => 1,
                'SO_REUSEADDR' => $isDarwin ? 4 : 2,
                'SO_REUSEPORT' => $isDarwin ? 512 : 15,
                'SO_TYPE' => $isDarwin ? 4104 : 3,
                'SO_ERROR' => $isDarwin ? 4103 : 4,
                'SO_DONTROUTE' => $isDarwin ? 16 : 5,
                'SO_BROADCAST' => $isDarwin ? 32 : 6,
                'SO_SNDBUF' => $isDarwin ? 4097 : 7,
                'SO_RCVBUF' => $isDarwin ? 4098 : 8,
                'SO_KEEPALIVE' => $isDarwin ? 8 : 9,
                'SO_OOBINLINE' => $isDarwin ? 256 : 10,
                'SO_LINGER' => $isDarwin ? 128 : 13,
                'SO_RCVLOWAT' => $isDarwin ? 4100 : 18,
                'SO_SNDLOWAT' => $isDarwin ? 4099 : 19,
                'SO_RCVTIMEO' => $isDarwin ? 4102 : 20,
                'SO_SNDTIMEO' => $isDarwin ? 4101 : 21,
                'SO_ACCEPTCONN' => $isDarwin ? 2 : 30,
                // MSG_* that diverge (the invariant MSG_OOB/PEEK/DONTROUTE/EOR are
                // in the plain table above).
                'MSG_TRUNC' => $isDarwin ? 16 : 32,
                'MSG_CTRUNC' => $isDarwin ? 32 : 8,
                'MSG_WAITALL' => $isDarwin ? 64 : 256,
                'MSG_DONTWAIT' => $isDarwin ? 128 : 64,
                // errno names ext/sockets exposes with a SOCKET_ prefix.
                'SOCKET_EAGAIN' => $isDarwin ? 35 : 11,
                'SOCKET_EWOULDBLOCK' => $isDarwin ? 35 : 11,
                'SOCKET_EINPROGRESS' => $isDarwin ? 36 : 115,
                'SOCKET_EINTR' => 4,
                'SOCKET_EPIPE' => 32,
                'SOCKET_ECONNREFUSED' => $isDarwin ? 61 : 111,
                'SOCKET_ECONNRESET' => $isDarwin ? 54 : 104,
                'SOCKET_ECONNABORTED' => $isDarwin ? 53 : 103,
                'SOCKET_EADDRINUSE' => $isDarwin ? 48 : 98,
                'SOCKET_EADDRNOTAVAIL' => $isDarwin ? 49 : 99,
                'SOCKET_ETIMEDOUT' => $isDarwin ? 60 : 110,
                'SOCKET_EHOSTUNREACH' => $isDarwin ? 65 : 113,
                'SOCKET_ENOTCONN' => $isDarwin ? 57 : 107,
                'SOCKET_EBADF' => 9,
                'SOCKET_EINVAL' => $isDarwin ? 22 : 22,
                'SOCKET_EMFILE' => $isDarwin ? 24 : 24,
                'SOCKET_ENFILE' => $isDarwin ? 23 : 23,
                'SOCKET_ENOBUFS' => $isDarwin ? 55 : 105,
                'SOCKET_ENOMEM' => $isDarwin ? 12 : 12,
                'SOCKET_EPROTO' => $isDarwin ? 100 : 71,
                'SOCKET_EACCES' => $isDarwin ? 13 : 13,
            ];
            // Linux-only names: php on Darwin does not define them.
            if (!$isDarwin) {
                $sock['TCP_USER_TIMEOUT'] = 18;
                $sock['SO_DETACH_REUSEPORT_BPF'] = 68;
                $sock['EAI_INPROGRESS'] = -100;
                $sock['EAI_CANCELED'] = -101;
                $sock['EAI_NOTCANCELED'] = -102;
                $sock['EAI_ALLDONE'] = -103;
                $sock['EAI_INTR'] = -104;
                $sock['EAI_IDN_ENCODE'] = -105;
            }
            if (isset($sock[$name])) { return new IntConst($sock[$name], Type::int_()); }
        }

        return null;
    }
}
