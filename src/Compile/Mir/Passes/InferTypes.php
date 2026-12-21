<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\StringConst;
use Compile\Mir\Walk;
use Compile\Mir\Spread_;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Invoke_;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Instanceof_;
use Compile\Mir\Cast;
use Compile\Mir\Cmp;
use Compile\Mir\Concat;
use Compile\Mir\Div;
use Compile\Mir\Echo_;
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
use Compile\Mir\Throw_;
use Compile\Mir\TryCatch_;
use Compile\Mir\MirCatch;
use Compile\Mir\Ternary;
use Compile\Mir\Switch_;
use Compile\Mir\SwitchArm_;
use Compile\Mir\Match_;
use Compile\Mir\MatchArm_;
use Compile\Mir\If_;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\Mod;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\Not_;
use Compile\Mir\Pass;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\DynProp_;
use Compile\Mir\StoreDynProp_;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\While_;
use Compile\Mir\Break_;
use Compile\Mir\Continue_;

/**
 * Intra-procedural type-inference pass.
 *
 * Refines every node's `$type` from `Type::unknown()` to a concrete
 * lattice node a later optimiser can key on, threading a `name → Type`
 * map for locals through the function body.
 *
 * Why the local map lives on `$this` and not in a `&$localTypes`
 * parameter: self-host pre-scan currently doesn't propagate nested
 * `array &$param` snapshots cleanly — copying a by-ref-bound array
 * into a fresh local inside a nested call doesn't actually
 * decouple it, and subsequent merges then read stale state. Holding
 * the map on the instance lets us snapshot it with a simple
 * `$saved = $this->localTypes;` value assignment and restore /
 * merge by re-assigning, which works.
 */
final class InferTypes implements Pass
{
    use InferNodes;
    use InferScans;
    use InferCalls;
    use InferNarrow;

    public const NAME = 'infer-types';

    public function name(): string { return self::NAME; }

    /** @return string[] */
    public function requires(): array { return [LowerFromAst::NAME]; }
    /** @var array<string, true>|null */
    private ?array $scopeNames = null;
    private ?\Compile\Mir\AnalysisContext $ctx = null;

    /**
     * Close the parameter → property → reader hop inside the run. Only the late
     * {@see NarrowReturns}: earlier, a widening that arrives a run sooner changes
     * what {@see Monomorphize} clones.
     */
    public bool $closePropHops = false;

    public function __construct(?\Compile\Mir\InferenceScope $scope = null,
                                ?\Compile\Mir\AnalysisContext $ctx = null)
    {
        $this->ctx = $ctx;
        if ($scope !== null && $scope->isTargeted()) {
            $this->scopeNames = [];
            foreach ($scope->functions as $name) { $this->scopeNames[$name] = true; }
        }
    }

    /**
     * Record whether this function's OBSERVABLE types moved.
     *
     * Observable = what a neighbour can see: the return (which reaches every
     * caller) and the argument types at each call (which reach every callee,
     * because a parameter is refined from its call sites). `ChangeSet` used to
     * carry only narrowed RETURNS, so the second direction was invisible and
     * every scope built from it was incomplete — the reason a closing full round
     * still found eight functions to narrow.
     *
     * Only ever called for a function this run actually re-inferred: one that was
     * not visited cannot have moved.
     */
    private function noteTypeChange(FunctionDef $fn): bool
    {
        if ($this->ctx === null) { return false; }
        $fp = $this->typeFingerprint($fn);
        $seen = isset($this->ctx->typeFp[$fn->name]);
        $old = $seen ? $this->ctx->typeFp[$fn->name] : 0;
        if ($seen && $old === $fp) { return false; }
        $this->ctx->typeFp[$fn->name] = $fp;
        if ($seen) { $this->ctx->changes->addFunction($fn->name); return true; }
        if ($this->ctx->seeded) { $this->ctx->changes->addNewFunction($fn->name); return true; }
        return false;
    }

    /**
     * An INT, not a string.
     *
     * The string version cost 1.5 GB of RSS: a per-node concatenation inside a
     * recursive walk, kept alive one fingerprint per function. Folding `crc32` of
     * the few short tags into an accumulator holds the same information for the
     * purpose it serves — "did this move?" — in 8 bytes and no allocation.
     */
    /**
     * Every function's observable-type fingerprint — the harness's ruler.
     *
     * {@see \Compile\Mir\Passes\NarrowReturns} uses it under
     * `MANTICORE_INFER_DIFF=1` to ask the only question that matters for scoped
     * inference: after a SCOPED pass, does a FULL pass still move anything? Each
     * name it prints is a function the scope failed to bring up to date.
     * @return array<string, int>
     */
    public function fingerprintAll(Module $module): array
    {
        $out = [];
        foreach ($module->functions as $fn) { $out[$fn->name] = $this->typeFingerprint($fn); }
        return $out;
    }

    /**
     * Every node's kind and type in walk order — the harness prints the first
     * line two passes disagree on, which names the node a scope missed.
     * @return string[]
     */
    public function typeDump(FunctionDef $fn): array
    {
        $out = [];
        $this->typeDumpNode($fn->body, $out);
        return $out;
    }

    /** @param string[] $out */
    private function typeDumpNode(Node $n, array &$out): void
    {
        $out[] = $n->kind . ' : ' . $n->type->toString();
        foreach (Walk::children($n) as $c) { $this->typeDumpNode($c, $out); }
    }

    private function typeFingerprint(FunctionDef $fn): int
    {
        $acc = $this->typeCode($fn->returnType);
        foreach ($fn->params as $p) { $acc = $this->fpMix($acc, $this->typeCode($p->type)); }
        $this->fpCallTypes($fn->body, $acc);
        return $acc;
    }

    private function signatureFingerprint(FunctionDef $fn): int
    {
        $acc = $this->typeCode($fn->returnType);
        foreach ($fn->params as $p) { $acc = $this->fpMix($acc, $this->typeCode($p->type)); }
        return $acc;
    }

    private function fpMix(int $acc, int $v): int
    {
        return (($acc * 131) + $v) & 4503599627370495;
    }

    private function typeCode(?Type $t): int
    {
        if ($t === null) { return 7; }
        $c = \crc32($t->kind);
        $cls = $t->class;
        if ($cls !== null) { $c = $c + 3 * \crc32($cls); }
        if ($t->element !== null) { $c = $c + 5 * \crc32($t->element->kind); }
        if ($t->key !== null) { $c = $c + 11 * \crc32($t->key->kind); }
        if ($t->numeric) { $c = $c + 17 + ($t->numericAtoms === Type::NUM_ANY ? 0 : 19 * $t->numericAtoms); }
        return $c;
    }

    private function fpCallTypes(Node $n, int &$acc): void
    {
        $k = $n->kind;
        // A closure literal's CAPTURES are what its body is seeded from, so they
        // are observable the way call arguments are.
        if ($k === Node::KIND_CALL || $k === Node::KIND_METHOD_CALL
            || $k === Node::KIND_STATIC_CALL || $k === Node::KIND_NEW_OBJ
            || $k === Node::KIND_INVOKE || $k === Node::KIND_CLOSURE) {
            $acc = $this->fpMix($acc, $this->typeCode($n->type));
            foreach (Walk::children($n) as $c) {
                $acc = $this->fpMix($acc, $this->typeCode($c->type));
            }
        }
        foreach (Walk::children($n) as $c) { $this->fpCallTypes($c, $acc); }
    }

    /**
     * fn name → the node kinds its body holds, plus `call:<short name>` for every
     * direct call. One walk per function per run, so a scan that looks for a RARE
     * node (a reference, a `static` local, a closure capture, `array_unshift`,
     * an element store by what it stores INTO — `se:<base kind>`)
     * skips the bodies that cannot hold it instead of walking every body on
     * every pass. Sound within a run: inference itself only mints StoreLocal /
     * LoadLocal / Block / IntConst nodes ({@see boxBackStore}), never a kind a
     * scan is gated on.
     * @var array<string, array<string, bool>>
     */
    private array $bodyKinds = [];

    private function bodyHas(FunctionDef $fn, string $kind): bool
    {
        // Read in place: copying the per-body set out (`$set = $this->bodyKinds[…]`)
        // retains and releases it on every call, and this runs millions of times.
        if (!isset($this->bodyKinds[$fn->name])) {
            $set = [];
            $this->collectBodyKinds($fn->body, $set);
            $this->bodyKinds[$fn->name] = $set;
        }
        return isset($this->bodyKinds[$fn->name][$kind]);
    }

    /**
     * Semi-naive module scans: per body, the nodes a scan's per-node step acts
     * on, in the pre-order a full `Walk::children` recursion visits them, under
     * three tags filled by ONE walk ({@see collectScanNodes}):
     *
     *   `callsite`  calls of every flavour (function, method, static, `new`,
     *               invoke) and property stores;
     *   `stores`    local and element stores;
     *   `byref`     the calls, the stores, `foreach`, references and closures.
     *
     * A scan whose per-node step reads only the node, its subtree and live
     * tables (types, params, the class hierarchy) replays the step over a list
     * instead of walking every node of every body again: within a run, bodies
     * change STRUCTURE only where inference re-ran or an entry store was
     * planted, while types move everywhere — and types are read live, never
     * cached. A list is valid while the body is the same object and its
     * {@see bodyGen} has not moved since it was taken.
     *
     * `MANTICORE_SCAN_VERIFY=1` re-collects every list on every use and aborts
     * on any difference, and each replaying scan also runs its original walk
     * and aborts when the aggregated facts differ — the regression guard for a
     * body mutation that forgets {@see touchBody}, or a per-node step that
     * starts reading traversal context.
     * @var array<string, Node[]> "tag|fn" → nodes
     */
    private array $scanNodes = [];
    /** @var array<string, Node> fn → the body its lists were taken from */
    private array $scanNodesBody = [];
    /** @var array<string, int> fn → the {@see bodyGen} its lists were taken at */
    private array $scanNodesGen = [];
    /** fn name → bumped on every structural change to its body.
     *  @var array<string, int> */
    private array $bodyGen = [];
    /** node kind → bit set of its tags: 1 callsite, 2 stores, 4 byref.
     *  @var array<string, int> */
    private array $scanKindTags = [];
    private ?bool $scanVerify = null;

    private function touchBody(string $fnName): void
    {
        $this->bodyGen[$fnName] = ($this->bodyGen[$fnName] ?? 0) + 1;
    }

    private function resetScanNodes(): void
    {
        $this->scanNodes = [];
        $this->scanNodesBody = [];
        $this->scanNodesGen = [];
        $this->bodyGen = [];
    }

    private function scanVerifyOn(): bool
    {
        if ($this->scanVerify === null) { $this->scanVerify = \getenv('MANTICORE_SCAN_VERIFY') === '1'; }
        return $this->scanVerify;
    }

    /**
     * `name|class` for every pair of a two-level set, in order — what
     * {@see scanSetDiff} compares a nested set by.
     * @param array<string, array<string, bool>> $m
     * @return array<string, bool>
     */
    private static function flatSet(array $m): array
    {
        $out = [];
        foreach ($m as $k => $inner) {
            foreach ($inner as $k2 => $unused) { $out[(string)$k . '|' . (string)$k2] = true; }
        }
        return $out;
    }

    /** The `$tag` list of `$fn`'s body ({@see $scanNodes}). @return Node[] */
    private function bodyNodesOf(FunctionDef $fn, string $tag): array
    {
        $name = $fn->name;
        $gen = $this->bodyGen[$name] ?? 0;
        $key = $tag . '|' . $name;
        if (isset($this->scanNodesBody[$name]) && $this->scanNodesBody[$name] === $fn->body
            && $this->scanNodesGen[$name] === $gen) {
            $cached = $this->scanNodes[$key];
            if ($this->scanVerifyOn()) {
                $c = [];
                $s = [];
                $b = [];
                $this->collectScanNodes($fn->body, $c, $s, $b);
                $fresh = $tag === 'callsite' ? $c : ($tag === 'stores' ? $s : $b);
                $n = \count($fresh);
                $same = $n === \count($cached);
                for ($i = 0; $same && $i < $n; $i = $i + 1) { $same = $fresh[$i] === $cached[$i]; }
                if (!$same) {
                    throw new \RuntimeException('MIR.infer: MANTICORE_SCAN_VERIFY: stale ' . $tag . ' node list for '
                        . $name . ' (' . (string)\count($cached) . ' cached, ' . (string)$n
                        . ' now) — a body mutation did not call touchBody()');
                }
            }
            return $cached;
        }
        $c = [];
        $s = [];
        $b = [];
        $this->collectScanNodes($fn->body, $c, $s, $b);
        $this->scanNodes['callsite|' . $name] = $c;
        $this->scanNodes['stores|' . $name] = $s;
        $this->scanNodes['byref|' . $name] = $b;
        $this->scanNodesBody[$name] = $fn->body;
        $this->scanNodesGen[$name] = $gen;
        return $tag === 'callsite' ? $c : ($tag === 'stores' ? $s : $b);
    }

    /**
     * @param Node[] $calls
     * @param Node[] $stores
     * @param Node[] $byref
     */
    private function collectScanNodes(Node $n, array &$calls, array &$stores, array &$byref): void
    {
        if ($this->scanKindTags === []) {
            $this->scanKindTags = [
                Node::KIND_CALL => 5, Node::KIND_METHOD_CALL => 5, Node::KIND_STATIC_CALL => 5,
                Node::KIND_NEW_OBJ => 5, Node::KIND_INVOKE => 5, Node::KIND_STORE_PROPERTY => 1,
                Node::KIND_STORE_LOCAL => 6, Node::KIND_STORE_ELEMENT => 6,
                Node::KIND_FOREACH => 4, Node::KIND_REF_ADDR => 4, Node::KIND_REF_CELL => 4,
                Node::KIND_CLOSURE => 4,
            ];
        }
        $t = $this->scanKindTags[$n->kind] ?? 0;
        if ($t !== 0) {
            if (($t & 1) !== 0) { $calls[] = $n; }
            if (($t & 2) !== 0) { $stores[] = $n; }
            if (($t & 4) !== 0) { $byref[] = $n; }
        }
        foreach (Walk::children($n) as $c) { $this->collectScanNodes($c, $calls, $stores, $byref); }
    }

    /**
     * '' when two scan maps hold the same keys in the same order with the same
     * Type objects; else the first difference.
     * @param array<string, Type> $a
     * @param array<string, Type> $b
     */
    private static function scanTypeMapDiff(string $what, array $a, array $b): string
    {
        $ka = \array_keys($a);
        $kb = \array_keys($b);
        $n = \count($ka);
        if ($n !== \count($kb)) {
            return ' ' . $what . ': ' . (string)$n . ' keys walked, ' . (string)\count($kb) . ' replayed;';
        }
        for ($i = 0; $i < $n; $i = $i + 1) {
            $k = (string)$ka[$i];
            if ($k !== (string)$kb[$i]) { return ' ' . $what . ': key #' . (string)$i . ' ' . $k . ' vs ' . (string)$kb[$i] . ';'; }
            if ($a[$k] !== $b[$k]) { return ' ' . $what . '[' . $k . ']: ' . $a[$k]->exactString() . ' vs ' . $b[$k]->exactString() . ';'; }
        }
        return '';
    }

    /**
     * The same for a map of strings.
     * @param array<string, string> $a
     * @param array<string, string> $b
     */
    private static function scanStrMapDiff(string $what, array $a, array $b): string
    {
        $ka = \array_keys($a);
        $kb = \array_keys($b);
        $n = \count($ka);
        if ($n !== \count($kb)) {
            return ' ' . $what . ': ' . (string)$n . ' keys walked, ' . (string)\count($kb) . ' replayed;';
        }
        for ($i = 0; $i < $n; $i = $i + 1) {
            $k = (string)$ka[$i];
            if ($k !== (string)$kb[$i]) { return ' ' . $what . ': key #' . (string)$i . ' ' . $k . ' vs ' . (string)$kb[$i] . ';'; }
            if ($a[$k] !== $b[$k]) { return ' ' . $what . '[' . $k . ']: ' . $a[$k] . ' vs ' . $b[$k] . ';'; }
        }
        return '';
    }

    /**
     * The same for a set (only the keys and their order count).
     * @param array<string, bool> $a
     * @param array<string, bool> $b
     */
    private static function scanSetDiff(string $what, array $a, array $b): string
    {
        $sa = [];
        foreach ($a as $k => $unused) { $sa[(string)$k] = '1'; }
        $sb = [];
        foreach ($b as $k => $unused) { $sb[(string)$k] = '1'; }
        return self::scanStrMapDiff($what, $sa, $sb);
    }


    /** @param array<string, bool> $keys */
    private function bodyHasAnyOf(FunctionDef $fn, array $keys): bool
    {
        $this->bodyHas($fn, Node::KIND_BLOCK);
        foreach ($this->bodyKinds[$fn->name] as $k => $unused) {
            if (isset($keys[$k])) { return true; }
        }
        return false;
    }

    /** @param array<string, bool> $set */
    private function collectBodyKinds(Node $n, array &$set): void
    {
        $set[$n->kind] = true;
        if ($n->kind === Node::KIND_CALL) {
            $fname = $n->function;
            $bs = \strrpos($fname, '\\');
            if ($bs !== false) { $fname = \substr($fname, $bs + 1); }
            $set['call:' . $fname] = true;
            $set['callf:' . $n->function] = true;
        } elseif ($n->kind === Node::KIND_STATIC_CALL || $n->kind === Node::KIND_METHOD_CALL) {
            $set['callm:' . $n->method] = true;
        } elseif ($n->kind === Node::KIND_NEW_OBJ) {
            $set['callm:__construct'] = true;
        } elseif ($n->kind === Node::KIND_STORE_ELEMENT) {
            $set['se:' . $n->array->kind] = true;
        }
        foreach (Walk::children($n) as $c) { $this->collectBodyKinds($c, $set); }
    }

    /** @return FunctionDef[] */
    private function functionsForScope(Module $module): array
    {
        if ($this->scopeNames === null) { return $module->functions; }
        $out = [];
        foreach ($module->functions as $fn) {
            if (isset($this->scopeNames[$fn->name])) { $out[] = $fn; }
        }
        return $out;
    }

    /**
     * The functions the LAST module scan actually retyped, and the call graph
     * that turns them into the set that has to be re-inferred.
     *
     * A scan widens one parameter and the rescan after it re-inferred the WHOLE
     * module — twice per run, 5.3 s of a 24 s front end on the compiler's own
     * source (`infer.rescan.byref_elem` + `infer.rescan.callsite_array`). The
     * touched set alone is NOT the answer: retyping F's parameter changes what F
     * returns and stores, so its callers and callees move with it — scoping to
     * `touched` only made the compiler refuse its own source with an array-key
     * repr conflict. {@see \Compile\Mir\DependencyIndex::invalidate} is exactly
     * that closure: transitively the callers, plus one hop of callees.
     * @var array<string, bool>
     */
    private array $rescanTouched = [];
    /** @var array<string, bool> properties the last scan retyped — their readers re-infer with the touched functions */
    private array $rescanProps = [];
    /** @var array<string, bool> properties {@see setPropType} retyped since the last {@see inferAfterPropScan} */
    private array $retypedProps = [];
    /** @var array<string, string[]> "fn#idx" → caller candidate params its erased sites forward */
    private array $callArgForward = [];
    /** @var array<string, bool> "fn#idx" → a by-ref param some site omits (its default null) */
    private array $omittedRefSites = [];
    private string $callArgScanFn = '';
    /** @var array<string, int> */
    private array $callArgScanParams = [];
    /** @var array<string, string[]> "fn#" → its candidate keys in `$cand` order, or null to scan `$cand` */
    private ?array $callArgCandByFn = null;

    /**
     * The candidate set of the call-site scan in flight: read by every call node, so it is a field and not an argument
     * (an array argument is copied into the callee's representation once per call).
     * @var array<string,bool>
     */
    private array $callArgCand = [];

    /**
     * Each candidate key under every prefix of it that ends in `#`, in `$cand`
     * order: the keys `str_starts_with($ck, $pre)` selects for a `$pre` that
     * ends in `#`, without a pass over every candidate per spread argument.
     * @param array<string, bool> $cand
     * @return array<string, string[]>
     */
    private static function candPrefixIndex(array $cand): array
    {
        $idx = [];
        foreach ($cand as $ck => $unused) {
            $ck = (string)$ck;
            $p = \strpos($ck, '#');
            while ($p !== false) {
                $idx[\substr($ck, 0, $p + 1)][] = $ck;
                $p = \strpos($ck, '#', $p + 1);
            }
        }
        return $idx;
    }

    /**
     * The candidate keys that start with `$pre` (which ends in `#`), in `$cand` order.
     * @param array<string, bool> $cand
     * @return string[]
     */
    private function candKeysWithPrefix(array $cand, string $pre): array
    {
        if ($this->callArgCandByFn !== null) { return $this->callArgCandByFn[$pre] ?? []; }
        $out = [];
        foreach ($cand as $ck => $unused) {
            $ck = (string)$ck;
            if (\str_starts_with($ck, $pre)) { $out[] = $ck; }
        }
        return $out;
    }

    private ?\Compile\Mir\DependencyIndex $callGraph = null;

    /**
     * The re-inference set for what the last scan touched, or null for "all".
     *
     * Built once per run: the function set is fixed inside one `run()`, and the
     * graph is one walk against the twelve full re-inferences it replaces.
     * @return array<string, bool>|null
     */
    /**
     * Re-infer after a property scan: the readers of what it retyped, following a change only as far
     * as types keep moving. A scan that changed something without naming a property re-infers all.
     */
    private function inferAfterPropScan(Module $module, string $reason): void
    {
        $props = $this->retypedProps;
        $this->retypedProps = [];
        if ($props === []) {
            $this->inferFunctionsForScope($module, $reason);
            return;
        }
        $seed = [];
        $graph = $this->depGraph($module);
        foreach ($props as $p => $_) {
            foreach ($graph->usersOfProp((string)$p) as $u => $__) { $seed[$u] = true; }
        }
        $this->inferPropagating($module, $reason, $seed);
    }

    /**
     * @return array<string,bool>|null
     */
    private function rescanScope(Module $module): ?array
    {
        if ($this->rescanTouched === []) { return null; }
        $out = [];
        foreach ($this->depGraph($module)->invalidate(\array_keys($this->rescanTouched)) as $name) {
            $out[$name] = true;
        }
        foreach ($this->rescanTouched as $name => $_) { $out[$name] = true; }
        return $out;
    }

    /**
     * Re-infer what a scan touched, and follow the change only as far as types keep moving
     * ({@see inferPropagating}): the touched functions plus the readers of the properties it
     * retyped. Whole-module rescans cost 2.3 s per pass on 130k functions for a handful of moves.
     */
    private function rescanPropagating(Module $module, string $reason): void
    {
        $seed = $this->rescanTouched;
        foreach ($this->rescanProps as $prop => $unused) {
            foreach ($this->depGraph($module)->usersOfProp((string)$prop) as $u => $unused2) { $seed[$u] = true; }
        }
        $this->rescanProps = [];
        $this->inferPropagating($module, $reason, $seed);
    }

    /**
     * The scoped pass: infer the seed wave, and whenever a function's observable
     * types move, pull its direct neighbours in ({@see
     * \Compile\Mir\DependencyIndex::neighbors}) — re-inferring one it already
     * visited, since that visit read the old types. A static transitive closure
     * reached 60-80% of the module; this reaches what actually moved. Each
     * function re-enters at most a few times: past that the change is left to
     * the next round, which the change set carries.
     */
    /**
     * Pull the readers of every property retyped since the last call into the
     * scope. @return array<string, bool> the functions pulled in
     */
    private function absorbRetypedProps(): array
    {
        $pulled = [];
        if ($this->scopeNames === null || $this->ctx === null) { return $pulled; }
        foreach ($this->ctx->changes->props as $prop => $unused) {
            if (isset($this->propsAbsorbed[$prop])) { continue; }
            $this->propsAbsorbed[$prop] = true;
            foreach ($this->ctx->dependencies->usersOfProp((string)$prop) as $u => $unused2) {
                $this->scopeNames[$u] = true;
                $pulled[$u] = true;
            }
        }
        return $pulled;
    }

    private function inferScopedWorklist(Module $module): void
    {
        $this->absorbRetypedProps();
        $seed = [];
        foreach ($this->functionsForScope($module) as $fn) { $seed[$fn->name] = true; }
        $this->inferPropagating($module, 'scoped', $seed);
    }

    /** The call graph a propagation walks: the analysis context's when there is
     *  one (kept current across Monomorphize), else this run's own. */
    private function depGraph(Module $module): \Compile\Mir\DependencyIndex
    {
        if ($this->ctx !== null) { return $this->ctx->dependencies; }
        if ($this->callGraph === null) {
            $this->callGraph = \Compile\Mir\DependencyIndex::build($module);
        }
        return $this->callGraph;
    }

    /**
     * Re-infer `$seed`, and whenever a function's observable types MOVE across
     * its re-inference — the fingerprint before against the one after — pull
     * its direct neighbours in ({@see \Compile\Mir\DependencyIndex::neighbors}),
     * re-inferring one it already visited, since that visit read the old types.
     * A static transitive closure over the callers reached most of the module
     * for a change that moved a handful of functions. A function re-enters at
     * most a few times; past that the change set carries it to the next round.
     * A scoped pass widens its scope with whatever it pulls in.
     *
     * @param array<string, bool> $seed
     */
    private function inferPropagating(Module $module, string $reason, array $seed): int
    {
        $graph = $this->depGraph($module);
        /** @var FunctionDef[] $queue */
        $queue = [];
        /** @var array<string, bool> $pending */
        $pending = [];
        foreach ($module->functions as $fn) {
            if (!isset($seed[$fn->name])) { continue; }
            $queue[] = $fn;
            $pending[$fn->name] = true;
            if ($this->scopeNames !== null) { $this->scopeNames[$fn->name] = true; }
        }
        /** @var array<string, int> $visits */
        $visits = [];
        $startNs = \Compile\Stats::now();
        $moved = 0;
        for ($i = 0; $i < \count($queue); $i = $i + 1) {
            $fn = $queue[$i];
            unset($pending[$fn->name]);
            $visits[$fn->name] = ($visits[$fn->name] ?? 0) + 1;
            $before = $this->typeFingerprint($fn);
            $sigBefore = $this->signatureFingerprint($fn);
            $this->inferFunction($fn);
            $this->noteTypeChange($fn);
            if ($this->typeFingerprint($fn) === $before) { continue; }
            $moved = $moved + 1;
            // A signature that held still is invisible to callers: only the types
            // this body passes down moved, and those reach its callees alone.
            $next = $this->signatureFingerprint($fn) === $sigBefore
                ? $graph->calleesOfFn($fn->name) : $graph->neighbors($fn->name);
            foreach ($next as $nb => $unused) {
                if (isset($pending[$nb]) || ($visits[$nb] ?? 0) >= 4) { continue; }
                $nfn = $this->fnByName[$nb] ?? null;
                if ($nfn === null) { continue; }
                if ($this->scopeNames !== null) { $this->scopeNames[$nb] = true; }
                $pending[$nb] = true;
                $queue[] = $nfn;
            }
        }
        if (\Compile\Stats::$on) {
            \Compile\Stats::line('    propagate ' . $reason . ' seed=' . (string)\count($seed) . ' visits=' . (string)\count($queue) . ' moved=' . (string)$moved . ' ms=' . (string)\intdiv(\Compile\Stats::now() - $startNs, 1000000));
            \Compile\Stats::bump('infer.rescan.' . $reason . '.calls', 1);
            \Compile\Stats::bump('infer.rescan.' . $reason . '.functions', \count($queue));
            \Compile\Stats::line('    propagate ' . $reason . ' seed=' . (string)\count($seed) . ' visited=' . (string)\count($queue));
        }
        return $moved;
    }

    /**
     * A full run moved the facts of `$movedNames` after its own walk read them: re-infer those bodies and their
     * neighbours with this instance's tables. Returns how many functions' types still moved — 0 means a closing
     * full run would find nothing to do.
     * @param array<string, bool> $movedNames
     */
    public function reinferAfterMoved(Module $module, array $movedNames): int
    {
        $seed = $movedNames;
        foreach ($movedNames as $name => $unused) {
            foreach ($this->depGraph($module)->neighbors((string)$name) as $nb => $alsoUnused) { $seed[$nb] = true; }
        }
        return $this->inferPropagating($module, 'moved_light', $seed);
    }

    /**
     * A LIGHT round after {@see NarrowReturns} narrowed `$narrowed`: re-infer
     * the bodies that observe those returns, with the tables and scan state of
     * this instance's last {@see run}, and follow the change only as far as
     * types keep moving. No module scan runs — the caller closes on a full run.
     * @param array<string, bool> $narrowed
     */
    public function reinferAfterNarrow(Module $module, array $narrowed): void
    {
        $seed = [];
        foreach ($module->functions as $fn) {
            if (!isset($narrowed[$fn->name])) { continue; }
            $this->sigs[$fn->name] = $fn->returnType;
            foreach ($this->depGraph($module)->neighbors($fn->name) as $nb => $unused) { $seed[$nb] = true; }
        }
        $this->inferPropagating($module, 'narrow_light', $seed);
    }

    /**
     * A LIGHT round after {@see TypeCheck} dropped a docblock param claim of `$dropped`: re-infer those bodies and
     * their callers with this instance's tables, following the change only as far as types keep moving. No module
     * scan runs — the caller closes on a full run.
     * @param array<string, bool> $dropped
     */
    public function reinferAfterClaimDrop(Module $module, array $dropped): void
    {
        $seed = $dropped;
        foreach ($dropped as $name => $unused) {
            foreach ($this->depGraph($module)->neighbors((string)$name) as $nb => $alsoUnused) { $seed[$nb] = true; }
        }
        $this->inferPropagating($module, 'claim_light', $seed);
    }

    /**
     * A LIGHT round after {@see Monomorphize} spliced new functions `$seed` into
     * the module: register them, then re-infer them and everything that calls
     * them, with the tables of this instance's last {@see run}. No module scan
     * runs; the next full inference covers these bodies.
     * @param array<string, bool> $seed
     */
    public function reinferAfterSplice(Module $module, array $seed): void
    {
        foreach ($module->functions as $fn) {
            if (!isset($seed[$fn->name])) { continue; }
            if (!isset($module->declaredReturnTypes[$fn->name])) {
                $module->declaredReturnTypes[$fn->name] = $fn->returnType;
            }
            $this->sigs[$fn->name] = $fn->returnType;
            $this->fnByName[$fn->name] = $fn;
            if ($fn->returnType->kind === Type::KIND_UNKNOWN && !$fn->isExtern) {
                $this->undeclaredReturnFns[$fn->name] = true;
            }
        }
        $this->declaredReturns = $module->declaredReturnTypes;
        $this->callGraph = null;
        $this->bodyKinds = [];
        $this->resetScanNodes();
        $all = $seed;
        foreach ($seed as $name => $unused) {
            foreach ($this->depGraph($module)->neighbors($name) as $nb => $alsoUnused) { $all[$nb] = true; }
        }
        $this->inferPropagating($module, 'mono_light', $all);
    }

    /**
     * Every node type of every function in `$names`, as one string: equal
     * digests mean a re-inference moved nothing there. By Type INSTANCE: one id
     * is one type, and two equal types that are separate objects only cost
     * the caller one more round.
     * @param array<string, bool> $names
     */
    private function bodyTypeDigest(Module $module, array $names): string
    {
        $acc = '';
        foreach ($module->functions as $fn) {
            if (!isset($names[$fn->name])) { continue; }
            $this->digestIds = [];
            $this->digestNode($fn->body);
            $acc .= $fn->name . '=' . \implode(',', $this->digestIds) . ';';
        }
        return $acc;
    }

    /**
     * A hash of every node's exact type in one function, for a table that
     * outlives the run. By content, not instance as {@see bodyTypeDigest} is: an
     * inference rebuilds its shapes, so their ids move while the types do not.
     */
    private function bodyDigest(FunctionDef $fn): int
    {
        $acc = 0;
        $this->exactDigestNode($fn->body, $acc);
        return $acc;
    }

    private function exactDigestNode(Node $n, int &$acc): void
    {
        $acc = $this->fpMix($acc, \crc32($n->type->exactString()));
        foreach (Walk::children($n) as $c) { $this->exactDigestNode($c, $acc); }
    }

    /** @var int[] */
    private array $digestIds = [];

    private function digestNode(Node $n): void
    {
        $this->digestIds[] = $n->type->id;
        foreach (Walk::children($n) as $c) { $this->digestNode($c); }
    }

    private function collectClosureNodes(Node $n): void
    {
        if ($n->kind === Node::KIND_CLOSURE) {
            $this->closureNodeByName['__closure_' . (string)$n->id] = $n;
            $this->sawClosures = true;
        }
        foreach (Walk::children($n) as $c) { $this->collectClosureNodes($c); }
    }

    /**
     * Re-infer the current scope and record its aggregate cost.
     * @param array<string, bool>|null $only
     */
    private function inferFunctionsForScope(Module $module, string $reason = 'other', ?array $only = null): void
    {
        // A scoped pass takes a property a scan just retyped IN THIS RUN to its
        // readers now — left to the change set they would only follow a round
        // later, and the round loop could already have closed.
        $pulled = $this->absorbRetypedProps();
        if ($only !== null) {
            foreach ($pulled as $u => $unused) { $only[$u] = true; }
        }
        $functions = $this->functionsForScope($module);
        if ($only !== null) {
            $selected = [];
            foreach ($functions as $fn) {
                if (isset($only[$fn->name])) { $selected[] = $fn; }
            }
            $functions = $selected;
        }
        $startNs = \Compile\Stats::now();
        if (\Compile\Stats::$on) {
            \Compile\Stats::bump('infer.rescan_calls', 1);
            \Compile\Stats::bump('infer.rescan_functions', \count($functions));
            \Compile\Stats::bump('infer.rescan.' . $reason . '.calls', 1);
            \Compile\Stats::bump('infer.rescan.' . $reason . '.functions', \count($functions));
        }
        foreach ($functions as $fn) { $this->inferFunction($fn); $this->noteTypeChange($fn); }
        if (\Compile\Stats::$on) {
            $ms = \intdiv(\Compile\Stats::now() - $startNs, 1000000);
            \Compile\Stats::bump('infer.rescan.' . $reason . '.ms', $ms);
            \Compile\Stats::line('    rescan ' . $reason . ' fns=' . (string)\count($functions) . ' ms=' . (string)$ms);
        }
    }

    /** @var array<string, Type> */
    private array $localTypes = [];
    /** @var array<string, Type> a local an `instanceof` guard narrowed and nothing
     *  stored since → the type its SLOT still holds ({@see slotView}) */
    private array $narrowSlots = [];
    /** @var array<string, Type> current fn's param name → declared type. A
     *  concrete-element array param stays authoritative across a store: a
     *  cell-array value assigned to it de-cellifies (see inferStoreLocal). */
    private array $currentParamTypes = [];
    /** @var array<string, bool> by-reference params of the function being inferred */
    private array $currentByRefParams = [];
    /** @var array<string, bool> by-value bare-`array` params of the function being inferred */
    private array $arrayHintedParamNames = [];
    /** @var array<string,string> kind-alias local → object local: a `$k = $obj->kind`
     *  binding, so a later `$k === Node::KIND_X` narrows $obj (the `$k = $n->kind`
     *  dispatch idiom). Reset per function; a re-store to $k drops its entry. */
    private array $kindAliasOf = [];
    /** @var array<string, Type> "Class::prop" → value type, built by
     *  {@see scanAssocProps} (instance state, not a by-ref recursion param). */
    private array $assocFound = [];
    /** @var array<string, bool> "Class::prop" first met through a nested store (`$this->p[$k][] = $v`) */
    private array $assocNested = [];
    /** @var array<string, Type> "Class::prop" → element type, built by
     *  {@see findPropReturns} (instance state — by-ref recursion is unsound
     *  under self-host, [[selfhost_array_ref_nesting]]). */
    private array $propReturnsFound = [];
    /** @var array<string, string> "Class::prop" → the getters' index kind: 's' string, 'i' int, 'm' mixed */
    private array $propReturnsKeyKind = [];
    /** @var array<string, bool> param name → used-as-string, built by
     *  {@see detectStringElemUse} (instance state, same reason). */
    private array $strParamsFound = [];
    /** @var array<string,bool> locals that receive a string-keyed element store */
    private array $assocLocals = [];
    /** @var array<string,bool> string locals that are `++`'d — the slot rides a
     *  CELL (numeric string → int/float, else Perl-incremented string). */
    private array $incStrLocals = [];
    /** @var array<string,bool> locals stored with a CELL (dynamic int-or-string)
     *  key — an erased-source rebuild like `$o[$k]=…` over a bare-array foreach.
     *  Typed assoc[cell,*] so the key rides a tagged cell (key_cell_at/set_cell)
     *  end-to-end, preserving int AND string keys through the array. */
    private array $cellKeyLocals = [];
    /** @var array<string,bool> locals that receive a definitively INT-keyed element
     *  store (`$m[5]=…`). When a local has BOTH an int key here AND a string key
     *  ({@see $assocLocals}), it is a MIXED-key array → promoted to cellKeyLocals
     *  so foreach reads key_cell_at (a tagged int|string cell) instead of key_at
     *  (raw i64) — else the int key is read as a string ptr and faults. */
    private array $intKeyLocals = [];
    /** @var array<string,bool> locals that receive a LITERAL string-keyed store
     *  (`$m["a"]=…`); paired with {@see $intKeyLocals} → a mixed-key cell array. */
    private array $strLitKeyLocals = [];
    /** @var array<string,bool> array locals whose element stores carry ≥2 distinct
     *  value KINDS (e.g. int + string + array) → a genuinely mixed array, so its
     *  element is seeded CELL up front and held there. Without the pre-seed, a
     *  single-pass refinement leaves the EARLY stores typed by the unrefined
     *  (scalar) element → they store raw and read back as garbage. */
    private array $cellElemLocals = [];
    /** @var array<string,array<string,bool>> per-array-local set of coarse store
     *  value classes, collected pre-inference to detect heterogeneity. */
    private array $assocValClasses = [];
    /** @var string[] `ref_alias` targets of the function being inferred, parallel to {@see $aliasSources}. */
    private array $aliasTargets = [];
    /** @var string[] */
    private array $aliasSources = [];
    /** @var array<string,string> by-ref foreach value var → the array local it walks: a store to it IS an element store */
    private array $byRefFeBind = [];
    /** @var array<string, bool> locals a RefCell_ points at, in the function
     *  currently being inferred. A CELL for their whole lifetime. */
    private array $refCellLocalsCur = [];

    /** fn name => [local name => true]: locals a post-inference store scan proved
     *  hold CELL elements, seeded on the next pass. {@see scanLocalElemFromStores}
     *  @var array<string, array<string, bool>> */
    private array $forcedCellElemLocals = [];
    /** fn name => [local name => true]: locals handed BY-REF to a callee that
     *  appends a FOREIGN element type. Kept apart from {@see $forcedCellElemLocals}
     *  because this one also disqualifies a RECORD local — an all-string-key
     *  literal keeps per-field types, and the callee is about to write a field
     *  the record has no slot repr for. {@see scanByRefElemWiden}
     *  @var array<string, array<string, bool>> */
    private array $byRefCellElemLocals = [];
    /** @var array<string, Type> {@see Module::$inferByRefAdoptLocals} */
    private array $byRefAdoptLocals = [];
    /** @var array<string, Type> local => the param type it is handed to, the current body's ({@see InferScans::widenIfForeign}) */
    private array $byRefAdoptFound = [];
    /** @var array<string, bool> {@see Module::$inferByRefElemRetyped} */
    private array $byRefElemRetyped = [];
    /** @var array<string, array<string, bool>> the {@see $forcedCellElemLocals} entries a by-ref CAPTURE proved; kept on the module across runs */
    private array $byRefCaptureElemLocals = [];
    /** fn name => [local name => true]: one side of a BY-REF CAPTURE whose two
     *  frames disagreed about the kind in that shared word. Both the outer local
     *  and the closure's capture param are recorded, and both become a CELL — the
     *  word is one slot, so it has one representation. {@see scanByRefCaptureWiden}
     *  @var array<string, array<string, bool>> */
    private array $byRefCaptureCellLocals = [];
    /** @var array<string,bool> array locals whose element is an inner array built
     *  from an EMPTY `[]` literal (`$a[k] = []`) — the inner element infers
     *  vec[unknown] (raw). Paired with {@see $nestedScalarStoreLocals}. */
    private array $emptyArrValLocals = [];
    /** @var array<string,bool> array locals receiving a nested SCALAR store into a
     *  subscript element (`$a[k][…] = scalar`). Combined with a prior empty inner
     *  `[]` this makes the inner array genuinely mixed → its element must be a
     *  CELL, else the scalar is written raw into a vec[unknown] and read as
     *  garbage. Distinct from the flat mixed case ({@see $cellElemLocals}): here
     *  the local's VALUE is a vec[cell], not a bare cell. */
    private array $nestedScalarStoreLocals = [];
    /** @var array<string,bool> array locals promoted to a vec-of-cell VALUE element
     *  (nested subscript case). Held across binding + store refinement. */
    private array $nestedCellVecLocals = [];
    /** @var array<string,bool> locals ever assigned an all-string-literal-key
     *  array literal (a record CANDIDATE). */
    private array $recordLitLocals = [];
    /** @var array<string,bool> locals disqualified from record shape — element-
     *  mutated (`$x[k]=…`) or assigned a non-record value. */
    private array $recordDisqualified = [];
    /** @var array<string,bool> locals whose type keeps a {@see Type::record}
     *  shape (candidate ∧ not disqualified) — held across binding so a consumer
     *  (json_encode) can specialize by field type. */
    private array $recordLocals = [];
    /** @var array<string,bool> scalar locals that ever receive a float-producing
     *  value — a float SLOT, so an int init/store (`$s = 0` before a `$s += 1.5`
     *  loop) is coerced, not bit-stored, and a loop back-edge can't erase it to
     *  unknown (int ∪ float). Seeded before body inference. */
    private array $floatLocals = [];
    /** @var array<string,bool> locals whose if/else branches bind them to
     *  distinct scalar kinds — flow-promoted to a cell at the merge (this fn).
     *  Each merging branch gets an appended self-boxing `$x = box($x)` so the
     *  slot is a self-describing cell AFTER the if; reads before/inside the
     *  branches stay concrete (forward inference), reads after read the cell. */
    private array $cellMergeLocals = [];
    /** @var array<string,bool> locals used as an ARITHMETIC operand (`+ - * / %`,
     *  unary `-`) anywhere in the fn. Discriminates the one ambiguous loop shape:
     *  a `null`-seeded accumulator whose body types UNKNOWN. `unknown + int` is
     *  itself unknown (the body can't type until the entry does), so both the
     *  OBJECT accumulator (`$acc = $acc ?? $x; … $acc->merge($x)`) and the NUMERIC
     *  one land on the same UNKNOWN body — and {@see isPointerKind} counts UNKNOWN
     *  as a pointer, so both took the raw ptr-0 path. That is right for the object
     *  (a raw handle it can dispatch on) and WRONG for the numeric: raw 0 is
     *  indistinguishable from a real `0`, so an empty loop returned `int(0)` where
     *  php says NULL. Arith use is the signal that the slot is numeric and must
     *  carry a tag. */
    private array $arithUsedLocals = [];
    /** @var array<string,bool> locals whose kind CHANGES across a loop back-edge
     *  (`$x = 0; while (…) { $x = getenv("H"); }`) — promoted to a cell for the
     *  WHOLE function. The if/else shadow-store trick can't work here: a read at
     *  the top of iteration 2 already sees the slot the body wrote, so the slot
     *  must be self-describing from its FIRST store, not merely after the loop.
     *  Discovered during inference (a call's kind isn't knowable to a pre-scan),
     *  so a promotion re-runs the function — see inferFunction. */
    private array $cellLoopLocals = [];
    /** @var array<string, bool> the {@see $cellLoopLocals} a loop re-kinds between int, float and int|float only:
     *  pinned `int|float` (a numeric cell), so the backends may keep them unboxed (Compile\Mir\NumLocals) */
    private array $numLoopLocals = [];
    /** The body of the function being inferred ({@see InferNodes::inferForeach}'s
     *  read-past-the-loop test). */
    private ?Block $inferFnBody = null;
    /** @var array<string, bool> foreach bindings boxed back on every path out
     *  of the loop being inferred ({@see boxBackBeforeJumps}): an arm's box-back
     *  before its jump serves that loop, never an if/else pair to unplant. */
    private array $loopExitNames = [];
    /** Open `try` bodies, innermost last: the first type each saw per name
     *  ({@see noteTryStore}). @var array<int, array<string, Type>> */
    private array $tryStoreFrames = [];
    /** Open loop / switch frames, innermost last, and the joined state each
     *  `break` / `continue` carries to that frame. Inference walks the tree
     *  forward, so a jump edge never meets the state it lands in unless it is
     *  recorded here and joined ({@see joinLocals}) at its target: the loop
     *  exit, the loop header (via the body end), the switch exit.
     *  @var array<int, array<string, Type>> */
    private array $jumpBreaks = [];
    /** @var array<int, array<string, Type>> */
    private array $jumpConts = [];
    /** @var array<int, bool> */
    private array $jumpBreakSet = [];
    /** @var array<int, bool> */
    private array $jumpContSet = [];
    /** @var array<int, bool> a `switch` frame: `continue` leaves it like `break` */
    private array $jumpIsSwitch = [];
    /** States a forward `goto` carries to a label not reached yet.
     *  @var array<string, array<string, Type>> */
    private array $gotoPending = [];
    /** The state at each label already passed (a backward `goto` joins it).
     *  @var array<string, array<string, Type>> */
    private array $labelStates = [];
    /** The CURRENT function's slice of {@see $byRefCaptureCellLocals} — the same
     *  role {@see $cellLoopLocals} plays for a loop-rekinded slot: every store
     *  boxes, every read dispatches by tag. @var array<string, bool> */
    private array $cellCaptureLocals = [];
    /** @var array<string,bool> locals a loop widens int→float (`$f = 1;` then
     *  `$f = 2.5` in the body). Same story, cheaper answer: the slot is a FLOAT,
     *  not a cell, so the pre-loop int store rides a sitofp ({@see floatLocals},
     *  which the syntactic scan only fills for a self-referential `$s += 1.5`). */
    private array $floatLoopLocals = [];
    /** @var array<string,Type> locals seeded `null` before a loop that the body
     *  assigns a POINTER value (`$acc = null; foreach (…) { $acc = $acc === null
     *  ? $x : $acc->merge($x); }` — the accumulator idiom). At loop entry the
     *  name is KIND_NULL, so the body's own `$acc === null` folds to a constant
     *  TRUE and the merge arm is never taken: the accumulator silently keeps the
     *  LAST item. Unlike the cell case the answer is not a cell — {@see
     *  Type::unionWith} already rules `null ∪ obj` = obj (PHP `?C`), and a null
     *  rides that slot raw as ptr 0 — so pin the name to the BODY type for the
     *  whole function and re-infer. Value is that type, not a bool. */
    private array $nullLoopLocals = [];
    /** @var array<string,Type> arrays built from `[]` whose ELEMENT type only the
     *  loop body proves (`$out = []; foreach (…) { $out[$n] = $line; … $out[$i] }`).
     *  Both sides of the back-edge are KIND_ARRAY, so the kind test in
     *  {@see loopMerge} sees no change and the entry's `vec[unknown]` stands —
     *  every index READ inside that same loop then rides the erased channel and
     *  hands back a raw pointer (a folded header printed as `4317833696 two`).
     *  Value is the merged ARRAY type, pinned from function entry, so the reads
     *  decode by the element the stores actually prove. Restricted to names in
     *  {@see localBuiltArrays}: re-typing an array that arrived from ANYWHERE
     *  else would claim its existing elements have a repr they do not have. */
    private array $elemLoopLocals = [];
    /** @var array<string,bool> locals whose every whole-value store in this
     *  function is an EMPTY array literal, and which are never handed to a call.
     *  Their entire content therefore comes from element stores right here, which
     *  is what makes {@see elemLoopLocals} sound: an empty array has no element
     *  whose representation a re-type could contradict. */
    private array $localBuiltArrays = [];
    /** @var array<string,Type> locals whose every whole-value store but an
     *  EMPTY array literal is one NESTED array type ({@see emptyLitNesting}):
     *  the literal binds as that type. */
    private array $emptyLitNest = [];
    /** Set when a loop promoted a NEW name this round (re-infer needed). */
    private bool $loopPromoGrew = false;
    /** @var array<string,bool> "fn|param" already boxed at entry — a promoted
     *  PARAM arrives raw, so the box-back store is prepended once, not per round. */
    private array $cellLoopBoxedParams = [];

    /** Set when scanCtorPropContainers retypes a property (triggers re-infer). */
    private bool $ctorPropChanged = false;

    /** @var array<string, string[]> constructor function name → parameter names */
    private array $ctorParamNamesCache = [];

    /** @var array<string, string[]> `Recv::method` → the classes whose body a virtual call can reach */
    private array $virtualBodies = [];

    /** @var array<string, bool> method name → is it answered by `__call` alone ({@see erasedMagicCallReturn}) */
    private array $erasedMagicAnswers = [];

    /** @var array<string, string[]> class/interface name → every class under it, itself included */
    private array $subtypesOf = [];
    private bool $subtypeIndexBuilt = false;

    /** @var array<string, bool> functions changed by the most recent widening scan */
    private array $lastInferenceChangedFunctions = [];

    /** @var array<string, Type> global var name → unified type across every
     *  scope (`__main` + all functions that `global $g`). A global-backed
     *  StaticLocalDecl_ is hard-lowered `int`; a function that only READS the
     *  global (no local store) would keep that int and mis-render/leak a
     *  string/obj. {@see scanGlobalTypes} joins all stores; the decl seeds
     *  from here so cross-scope reads carry the real type. */
    private array $globalVarTypes = [];

    /** @var array<string, Type> static-local CELL name → the type joined from
     *  every store to it in its function. A `static $x;` with no initialiser is
     *  hard-lowered `int` like a global-backed decl, and its value SURVIVES the
     *  call, so the read at the top of the next call (`if ($x) return $x;`) is
     *  not flow-reachable from the store that filled it — the join is the only
     *  way to type it. Keyed by cell, which is already unique per function+var.
     *  {@see scanStaticLocalTypes}. */
    private array $staticLocalTypes = [];

    /**
     * The functions the last scan that reported a change actually changed a
     * fact OF — a static local's type, a by-ref-arg local's cell promotion. Both
     * facts are private to the function that holds the local, so only that
     * function has anything to re-infer. The rescans used to re-infer the whole
     * module instead, and because each InferTypes run starts from fresh instance
     * state they re-discovered the same facts every run: three full module walks
     * per run, twelve runs a compile.
     * @var array<string, bool>
     */
    private array $rescanTargets = [];

    /** @var array<string, bool> properties whose readers a scoped pass already pulled in */
    private array $propsAbsorbed = [];

    /** @var array<string,bool> the global-backed names (`static $x`, `global $x`) of
     *  the function being inferred — one slot whose repr its decl decides for the
     *  whole program, never a branch merge. Reset per function. */
    private array $globalBackedNames = [];

    /** @var array<string,bool> the subset of {@see $globalBackedNames} bound to a
     *  GLOBAL's module cell (`@g_*`: `global $x`, a superglobal) — the names
     *  {@see $globalVarTypes} speaks for. Reset per function. */
    private array $globalCellBound = [];

    /** @var array<string,bool> every `global $x` name in the module. In `__main`
     *  these are global-backed WITHOUT a decl node ({@see EmitLlvmModule::
     *  emitFunction}), so a top-level store to one must not undo the unified
     *  {@see $globalVarTypes}. Meaningless outside `__main` — a same-named local
     *  in another scope is an ordinary local — hence the {@see $inMainBody} gate. */
    private array $mainGlobalNames = [];

    /** Whether the function being inferred is `__main`. */
    private bool $inMainBody = false;

    /** @var array<string,bool> functions whose return type was UNDECLARED (unknown
     *  before inference) — their return is re-narrowed from scratch, so the global
     *  re-infer may reset it to unknown to re-adopt a now-string global return. */
    private array $undeclaredReturnFns = [];

    /** @var array<string, Type> */
    private array $sigs = [];

    /** @var array<string,bool> locals handed to a by-ref param declared as a
     *  concrete scalar — the callee writes the slot back in ITS representation,
     *  so the loop-carried cell promotion must leave these names alone
     *  ({@see InferScans::scanRefPinnedNode}). */
    private array $refPinnedLocals = [];

    /** @var array<string,bool> locals bound by `$r = &f()` to the address of a CELL slot: every store through them boxes */
    private array $refBoundCell = [];

    /** @var array<string,Type> locals bound by `$r = &$o->p` to a typed scalar property → the declared type: a store through the reference is coerced to it */
    private array $refHeldType = [];

    /** @var array<string,string> the same locals → php's TypeError text for a string that does not fit */
    private array $refHeldMsg = [];

    /** @var array<string,bool> the current function's names whose slot is a word
     *  another frame writes too: a by-ref param, a by-ref capture param, a local
     *  a closure here captures by reference ({@see collectSharedWordLocals}). */
    private array $sharedWordLocals = [];

    /** @var array<string,string> "Cls::m" → the override body that answers a
     *  receiver typed Cls with no body of its own, '' for none
     *  ({@see InferScans::overrideBody}). */
    private array $overrideBodyMemo = [];

    /** The DECLARED return type per function ({@see Module::$declaredReturnTypes}),
     *  which is what the return adoptions in {@see InferNodes::inferFunction} test:
     *  `$fn->returnType` is rewritten in place by an earlier adoption, so reading
     *  it there asks "what did the LAST pass decide" instead of "what does the
     *  source say". A specialization whose params were narrowed to floats kept the
     *  `int` a previous pass adopted for the erased body.
     *  @var array<string, Type> */
    private array $declaredReturns = [];

    /** @var array<string, FunctionDef> name → def (for closure body re-infer) */
    private array $fnByName = [];

    /**
     * Closure fn name → its `Closure_` node (an object handle, like
     * {@see $fnByName} — NOT a Type[] array / Param mutation, both of which
     * mis-free under self-host). Filled by {@see inferClosure};
     * {@see inferFunction} reads the (already inferred) capture value types
     * from it to seed the closure body's capture locals. A second inference
     * pass picks these up. No localTypes snapshot/restore (the heisenbug zone).
     * @var array<string, Closure_>
     */
    private array $closureNodeByName = [];

    /** True once any closure node was recorded (gates the second pass). */
    private bool $sawClosures = false;

    /** True while inferring a CLOSURE body — gates cell+cell arithmetic to the
     *  runtime-promoting tagged path (a named fn's untyped-param arithmetic keeps
     *  the integer-raw path the self-build relies on). */
    private bool $inClosureBody = false;

    /** @var array<string, \Compile\Mir\ClassDef> */
    private array $classes = [];

    /** @var array<string, bool> class → no class at or below it reads `offsetGet` through anything but SplFixedArray's own */
    private array $fixedArrayGetPlainMemo = [];

    /** @var array<string, bool> class → no class at or below it overrides getIterator */
    private array $fixedArrayIterPlainMemo = [];
    /** @var array<string, string[]> {@see Module::$interfaceAncestors} */
    private array $interfaceAncestors = [];
    /** @var array<string, true> {@see Module::$interfaceNames} */
    private array $interfaceNames = [];

    /** {@see declarersOf}: method => the classes whose OWN table names it, in
     *  `$classes` order. `methodNames` is fixed at lowering, so this is per run.
     *  @var array<string, string[]> */
    private array $declarersIdx = [];
    private bool $declarersBuilt = false;

    /** {@see subclassPropType}: base => the classes that transitively extend it, in `$classes` order. Per run, like {@see $declarersIdx}.
     *  @var array<string, string[]> */
    private array $descendantsIdx = [];

    /** {@see concreteOverrideSig}: method => the classes `C` with a `C__method` signature, in `$classes` order; valid while
     *  the signature table has {@see $overrideCandsAt} entries.
     *  @var array<string, string[]> */
    private array $overrideCands = [];
    private int $overrideCandsAt = -1;

    /** @var array<string, \Compile\Mir\EnumDef> */
    private array $enums = [];

    /** The program's entry file, for a runtime message's `called in …`. */
    private string $moduleSourceFile = '';

    /** `#[TypeDef]` value types — kept apart from {@see $classes} because they
     *  have no runtime object form. Only `$byte->value` and `$byte->method()` consult them.
     *  @var array<string, \Compile\Mir\ClassDef> */
    private array $typeDefs = [];

    /**
     * A param typed `array` by its docblock ALONE and cast `(array)` in the body is not an array: the
     * cast is the author converting whatever arrives (Eloquent's `newFromBuilder($attributes)` is handed
     * the object rows PDO fetched). Trusting the claim made the cast a no-op over an object.
     */
    private function withdrawDocArrayClaims(FunctionDef $fn): void
    {
        // A prelude body stands in for a php builtin, which takes whatever it is given; an imported one is the library's.
        if ($fn->isPrelude || $fn->isExtern) {
            foreach ($fn->params as $p) { $p->docElemClaim = false; $p->docClaim = null; }
        }
        foreach ($fn->params as $p) {
            if (!$p->docOnly || $fn->body === null) { continue; }
            if ($this->castsParamToArray($fn->body, $p->name)) {
                $p->type = Type::cell();
                $p->arrayHinted = false;
                $p->docList = false;
                $p->docOnly = false;
                $p->docElemClaim = false;
                $p->docClaim = null;
            }
        }
    }

    private function castsParamToArray(Node $n, string $name): bool
    {
        if ($n->kind === Node::KIND_CAST && $n->target === 'array'
            && $n->operand->kind === Node::KIND_LOAD_LOCAL && $n->operand->name === $name) { return true; }
        foreach (Walk::children($n) as $ch) {
            if ($this->castsParamToArray($ch, $name)) { return true; }
        }
        return false;
    }

    public function run(Module $module): Module
    {
        $tRun = \Compile\Stats::now();
        $this->sigs = [];
        $this->dynNameLits = null;
        $this->callGraph = null;
        $this->recCallees = [];
        $this->rescanTouched = [];
        $this->bodyKinds = [];
        $this->resetScanNodes();
        $this->classes = $module->classes;
        $this->interfaceAncestors = $module->interfaceAncestors;
        $this->interfaceNames = $module->interfaceNames;
        $this->declarersIdx = [];
        $this->declarersBuilt = false;
        $this->descendantsIdx = [];
        $this->overrideCands = [];
        $this->overrideCandsAt = -1;
        $this->anyDeclarerBuilt = false;
        $this->enums = $module->enums;
        $this->moduleSourceFile = $module->sourceFile;
        $this->typeDefs = $module->typeDefs;
        $this->fnByName = [];
        $this->closureNodeByName = [];
        $this->sawClosures = false;
        $this->undeclaredReturnFns = [];
        foreach ($module->functions as $dfn) { $this->withdrawDocArrayClaims($dfn); }
        // The signature tables cover EVERY function, scoped run or not: a call
        // from inside the scope to a function outside it still has to see that
        // function's return, and a dispatch unions the returns of every class.
        foreach ($module->functions as $fn) {
            // Remember the DECLARED return before any adoption below rewrites
            // it in place — a monomorphic clone must start from the declaration,
            // not from a type derived for the generic body ({@see
            // Module::$declaredReturnTypes}). First registration wins: this pass
            // runs several times, and only the first sees the un-narrowed type.
            if (!isset($module->declaredReturnTypes[$fn->name])) {
                $module->declaredReturnTypes[$fn->name] = $fn->returnType;
            }
            $this->sigs[$fn->name] = $fn->returnType;
            $this->fnByName[$fn->name] = $fn;
            // An extern's UNKNOWN return is the library's answer, not a gap to
            // fill: the `.sig` writes "" precisely when the library erased it,
            // and the compiled body returns a raw word. Letting it into the
            // undeclared set would have this module infer a type for a body it
            // does not have — and there is no body to re-check it against.
            if ($fn->returnType->kind === Type::KIND_UNKNOWN && !$fn->isExtern) {
                $this->undeclaredReturnFns[$fn->name] = true;
            }
        }
        $this->declaredReturns = $module->declaredReturnTypes;
        $this->byRefCellElemLocals = $module->inferByRefCellElemLocals;
        $this->byRefAdoptLocals = $module->inferByRefAdoptLocals;
        $this->byRefElemRetyped = $module->inferByRefElemRetyped;
        $this->byRefCaptureCellLocals = $module->inferByRefCaptureCellLocals;
        $this->globalVarTypes = $module->inferGlobalVarTypes;
        $this->byRefCaptureElemLocals = $module->inferByRefCaptureElemLocals;
        foreach ($this->byRefCaptureElemLocals as $fnName => $locals) {
            foreach ($locals as $local => $unused) { $this->forcedCellElemLocals[$fnName][$local] = true; }
        }
        // A scoped run infers only part of the module, and a closure literal is
        // recorded when its DEFINER is inferred — a definer outside the scope
        // would leave its closure body with no capture seeds at all. Its nodes
        // keep the types the last run gave them, so record them up front.
        if ($this->scopeNames !== null) {
            foreach ($module->functions as $fn) {
                if (!isset($this->scopeNames[$fn->name])) { $this->collectClosureNodes($fn->body); }
            }
        }
        // Module pre-scan: a class property string-keyed anywhere
        // (`$this->prop[$k] = v`) is an assoc, not a vec. Retype it in the
        // ClassDef up front so its `[]` default + every load/store use the
        // assoc layout — the property analogue of the assocLocals scan.
        // Without this a bare `array $p = []` infers vec and a string-key
        // store reads the key ptr as an i64 index → wild gep → SIGBUS.
        $this->scanAssocProps($module);
        // Module pre-scan: a getter `M(): T { return $this->prop[$i]; }`
        // reveals that `prop` is a vec[T]. Without the element type the
        // borrowed-element return isn't +1-retained (Ownership::returnBorrowsObj
        // sees `unknown`), so the caller over-releases the shared element —
        // e.g. peek() freeing the Parser token vec out from under itself.
        // Module pre-scan: an array property that ever receives a MIXED/cell
        // value element store (`$this->prop[$k] = $mixed`, e.g. an ArrayAccess
        // `offsetSet(mixed $v)`) physically holds NaN-boxed cells, so its element
        // type must be CELL — else a read (`$this->prop[$k]`) returns a cell but
        // is typed scalar, and a `mixed`-return / `??` re-boxes it → double-box
        // (previously MASKED by the 48-bit truncation; see
        // representation_consistency_root).
        //
        // BEFORE the getter scan below: a heterogeneous slot is heterogeneous no
        // matter what one getter's return type says, and the getter scan only
        // fires on a still-unknown/bare property, so running this first is what
        // keeps it off. symfony's TableCell has both.
        $this->hasRefStoredElems = $module->hasRefStoredElems;
        $this->scanCellElemProps($module);
        $this->scanPropElementReturns($module);
        // BEFORE the first inference walk: a property a `&` points at from a
        // storing position is a CELL for its whole lifetime, and every read of
        // it in that walk has to already agree. Same one-slot-one-representation
        // rule the local promotion follows, and the same reason it is computed
        // up front rather than forced afterwards.
        $this->scanRefCellProps($module);
        $tWalk = \Compile\Stats::now();
        if ($this->scopeNames === null || $this->ctx === null) {
            foreach ($this->functionsForScope($module) as $fn) {
                $this->inferFunction($fn);
                $this->noteTypeChange($fn);
            }
        } else {
            $this->inferScopedWorklist($module);
        }
        $tPost = \Compile\Stats::now();
        // A local array passed BY-REF to a callee that APPENDS a FOREIGN element
        // (`push_str(array &$a){ $a[]='tail'; }` over `[1,2,3]`) is really a
        // MIXED array: left alone, the callee is narrowed to the caller's
        // vec[int] and then writes a raw string pointer into an int buffer.
        // Widen the CALLER's local to a cell element so both sides agree.
        // Runs here, before any call-site param refinement: those scans pin an
        // erased param to the element they observe, and an ASSOC param never
        // re-refines afterwards. A second pass runs after the local-element
        // scans below, for the callees whose foreignness is only visible once
        // their own rebuild buffer is typed. Bounded: a seed only widens to cell.
        $guard = 0;
        while ($guard < 4 && $this->scanByRefElemWiden($module)) {
            $this->rescanPropagating($module, 'byref_elem');
            $guard = $guard + 1;
        }
        // Call-site element inference: refine a bare-`array` param to vec[T]
        // when every call passes an array arg with the SAME scalar element T —
        // a user helper called as `f(["x","y"])`. Without it the element erases
        // to unknown, so a foreach value renders as a raw ptr and an
        // element-used-as-key lands under a positional int. Externs (the
        // separately-linked stdlib) can't be specialized this way.
        if ($this->scanCallSiteArrayElems($module)) {
            $this->rescanPropagating($module, 'callsite_array');
        }
        // A doc-declared `T[]` / `array<V>` param handed a STRING-KEYED array by
        // some call site: move it to the tagged key channel instead of refusing
        // the program. Runs after the call-site element scan so an argument
        // sourced from a now-typed callee is seen at its real shape.
        // Bounded, because the promotion travels one HOP per round: the
        // argument proves the parameter, the parameter's store proves the
        // property, and a getter over that property proves the next parameter.
        // Monotone (a slot only ever moves packed → tagged, never back), so the
        // guard is a backstop, not the termination argument.
        $docGuard = 0;
        while ($docGuard < 4 && $this->scanDocListKeyPromote($module)) {
            $this->rescanPropagating($module, 'doc_list_key');
            $docGuard = $docGuard + 1;
        }
        // Property-type inference from a whole-array assignment: `$this->p =
        // [1,"x"]` (a heterogeneous literal → vec[cell]) lifts that shape onto
        // the DECLARED property type so a later `$this->p[$i]` / foreach reads a
        // tagged cell instead of a raw i64 (the property analogue of a typed
        // local literal). Runs before the element scan so the shape is set first.
        $this->retypedProps = [];
        if ($this->scanPropTypeFromArrayAssign($module)) {
            $this->inferAfterPropScan($module, 'prop_type');
        }
        // Property-element inference from stores: a bare-`array` property that
        // only ever receives element stores of ONE concrete scalar/object type
        // (`$this->lines[] = $m` where `$m` settled to string via the call-site
        // pass above) is that vec[T]. Runs AFTER the call-site pass so a value
        // sourced from a now-typed param is seen concrete, not unknown. Without
        // it the property element stays erased and a read-back bitcasts each raw
        // i64 to a garbage double.
        $this->retypedProps = [];
        if ($this->scanPropElemFromStores($module)) {
            $this->inferAfterPropScan($module, 'prop_elem');
        }
        // The same, for a STATIC property. Its stores mostly sit outside the
        // declaring class, so neither the lowering-time AST scan nor the
        // instance scan above can reach them.
        $this->retypedProps = [];
        if ($this->scanStaticPropElemFromStores($module)) {
            $this->rescanProps = [];
            $this->rescanPropagating($module, 'static_prop_elem');
        }
        // By-ref param type inference: an UNTYPED (`cell`) `&$p` holds the
        // caller's RAW slot value (a string/array pointer), but a cell type
        // makes string/array ops misread it as a NaN-boxed value. Refine it to
        // the concrete type every call site passes (a TYPED `&$p` already works).
        if ($this->scanCallSiteRefParams($module)) {
            $this->inferFunctionsForScope($module, 'callsite_ref');
        }
        // An uninitialised `static $x;` is hard-lowered `int` and its value
        // outlives the call, so the read that OPENS the next call is not
        // reachable from the store that filled it and keeps the int. Join every
        // store and re-infer, exactly as the global unification below does.
        $this->rescanTargets = [];
        if ($this->scanStaticLocalTypes($module)) {
            foreach ($this->functionsForScope($module) as $fn) {
                if (isset($this->undeclaredReturnFns[$fn->name]) && isset($this->rescanTargets[$fn->name])) {
                    $fn->returnType = Type::unknown();
                    $this->sigs[$fn->name] = Type::unknown();
                }
            }
            $this->inferFunctionsForScope($module, 'static_local', $this->rescanTargets);
        }
        // Global var type unification: a `global $g` read in a scope that never
        // stores to it keeps the hard-lowered `int` type and mis-renders/leaks a
        // string/obj global. Join all stores and re-infer so pure-read scopes
        // pick up the real type.
        if ($this->scanGlobalTypes($module)) {
            // A pure-read return (`global $g; return $g;`) was locked to `int`
            // in pass 1 (the return narrowing only ADOPTS a scalar when the type
            // is still unknown). Reset every UNDECLARED return to unknown so the
            // re-infer re-adopts the now-string global return; declared returns
            // keep their hint.
            foreach ($this->functionsForScope($module) as $fn) {
                if (isset($this->undeclaredReturnFns[$fn->name])) {
                    $fn->returnType = Type::unknown();
                    $this->sigs[$fn->name] = Type::unknown();
                }
            }
            $this->inferFunctionsForScope($module, 'global');
        }
        // Element-as-key erasure: `$o=[]; foreach($a as $v){ $o[$v]=1; }` with a
        // now-typed string foreach value `$v` must make `$o` an ASSOC, not a vec.
        // scanLocalShapes runs at the START of inferFunction (before `$v` is
        // typed by inferForeach), so the first pass leaves `$o` a vec and a
        // string-key store appends positional ints. Once the value type is set
        // on the index node (prior passes), re-infer: scanLocalShapes reads the
        // node ->type and flips `$o`'s `[]` literal to assoc. Bounded loop —
        // each flip removes the vec base, so it converges in one iteration.
        // A pass that moved no type in its targets leaves the next one the very
        // same input, so it is the fixpoint: a `$v[$cellKey] = …` on a genuine
        // vec stays a match forever, and the loop re-inferred it to the guard
        // in every InferTypes run.
        $guard = 0;
        while ($guard < 4) {
            $targets = $this->untypedAssocKeyStoreFunctions($module);
            // A body re-inference left unmoved earlier, and that still has those
            // types, would only stay put again. These matches are mostly genuine
            // vecs, so across runs nearly all of the work was this.
            /** @var array<string, int> $before */
            $before = [];
            foreach ($module->functions as $fn) {
                if (!isset($targets[$fn->name])) { continue; }
                $d = $this->bodyDigest($fn);
                if (($module->inferAssocKeySettled[$fn->name] ?? -1) === $d) {
                    unset($targets[$fn->name]);
                } else {
                    $before[$fn->name] = $d;
                }
            }
            if (\count($targets) === 0) { break; }
            $this->inferFunctionsForScope($module, 'assoc_key', $targets);
            $guard = $guard + 1;
            $moved = false;
            foreach ($module->functions as $fn) {
                if (!isset($targets[$fn->name])) { continue; }
                $d = $this->bodyDigest($fn);
                if ($d === $before[$fn->name]) {
                    $module->inferAssocKeySettled[$fn->name] = $d;
                } else {
                    $moved = true;
                }
            }
            if (!$moved) { break; }
        }
        // Element erasure on a LOCAL: `$out = []` whose only clue is a store of an
        // already-CELL value (`$out[$k] = $v`). The pre-inference scan can't type a
        // variable, so the local kept vec[unknown] and its reads came back raw.
        // Bounded — a seed only widens unknown → cell, so it converges at once.
        $guard = 0;
        while ($guard < 4 && $this->scanLocalElemFromStores($module)) {
            $this->inferFunctionsForScope(
                $module, 'local_elem', $this->lastInferenceChangedFunctions,
            );
            $guard = $guard + 1;
        }
        // The same erasure through a MUTATING BUILTIN instead of a store:
        // `array_unshift($local, 's', 2)` has no signature for the by-ref scans
        // to read ({@see scanUnshiftElemWiden}).
        $guard = 0;
        while ($guard < 4 && $this->scanUnshiftElemWiden($module)) {
            $this->inferFunctionsForScope(
                $module, 'unshift_elem', $this->lastInferenceChangedFunctions,
            );
            $guard = $guard + 1;
        }
        // …and through a NESTED store: `$t[] = ['a', 'b']; $t[0][2] = true;`
        // writes a bool into an inner `string[]` ({@see scanNestedElemStoreWiden}).
        $guard = 0;
        while ($guard < 4 && $this->scanNestedElemStoreWiden($module)) {
            $this->inferFunctionsForScope(
                $module, 'nested_elem', $this->lastInferenceChangedFunctions,
            );
            // A callee the call-site scans pinned to the pre-widening element
            // (`array_reverse($t)`) is re-observed against the widened local.
            if ($this->scanCallSiteArrayElems($module)) {
                $this->rescanPropagating($module, 'nested_elem_callsite_array');
            }
            $guard = $guard + 1;
        }
        // A local array passed BY-REF to a callee that APPENDS a FOREIGN element
        // (`push_str(array &$a){ $a[]='tail'; }` over `[1,2,3]`) is really a
        // MIXED array: left alone, the callee is narrowed to the caller's
        // vec[int] and then writes a raw string pointer into an int buffer.
        // Widen the CALLER's local to a cell element so both sides agree.
        // Runs LAST of the element scans, because a rebuild-and-assign-back
        // callee (`$input = $out;`, array_splice) is only foreign once $out's
        // own element is settled. The callee's param was pinned to the
        // pre-widening element by the call-site scans above, so re-run the
        // element observation right here — a vec[cell] argument is ground truth
        // there and overrides an earlier refinement.
        $guard = 0;
        while ($guard < 4 && $this->scanByRefElemWiden($module)) {
            $this->inferFunctionsForScope($module, 'byref_elem_second');
            if ($this->scanCallSiteArrayElems($module)) {
                $this->rescanPropagating($module, 'byref_elem_callsite_array');
            }
            $guard = $guard + 1;
        }
        // A BY-REF captured local is ONE word shared by two frames, so it has one
        // representation and both frames have to agree on it. Runs after the
        // element scans because the disagreement is only visible once both the
        // capture site and the closure body have been typed once.
        $guard = 0;
        while ($guard < 4 && $this->scanByRefCaptureWiden($module)) {
            $this->rescanPropagating($module, 'byref_capture');
            $guard = $guard + 1;
        }
        // A local handed to a `mixed &` parameter is likewise one word two
        // frames share, and the callee may make it any kind.
        // A true fixpoint over the two by-ref scans, which only ever widen: a
        // retyped `int &$i` makes its callers' slots cells
        // ({@see InferScans::scanRefCellArgWiden}), a caller that FORWARDS its
        // own `int &$j` there is then a retype of its own
        // ({@see InferScans::scanByRefParamRetype}), and a callee's by-ref array
        // param retyped this round widens its callers' arrays the next
        // ({@see InferScans::retypeByRefParamElems}) — one call-chain hop per
        // round at worst. Every set it grows is monotone (a name or a param only
        // ever turns cell), so it terminates; the cap is a chain longer than the
        // module has functions, which only a bug makes, and it fails the build
        // instead of leaving the far callers raw.
        $rounds = 0;
        $cap = \count($module->functions) + 8;
        while (true) {
            $this->rescanTargets = [];
            $retyped = $this->scanByRefParamRetype($module);
            if ($retyped) {
                $this->inferFunctionsForScope($module, 'byref_param_retype', $this->rescanTargets);
            }
            $this->rescanTargets = [];
            $widened = $this->scanRefCellArgWiden($module);
            if ($widened) {
                $this->inferFunctionsForScope($module, 'byref_cell_arg', $this->rescanTargets);
            }
            $this->rescanTargets = [];
            // A retyped param captured `use (&$i)` is a cell at the capture
            // site now, and the closure's side of that word must follow.
            $captured = $retyped && $this->scanByRefCaptureWiden($module);
            if ($captured) { $this->rescanPropagating($module, 'byref_capture'); }
            if (!$retyped && !$widened && !$captured) { break; }
            $rounds = $rounds + 1;
            if ($rounds > $cap) {
                throw new \RuntimeException('MIR.infer: the by-ref widening did not converge in '
                    . (string)$cap . ' rounds — a set that should only grow changed back');
            }
        }
        // Post-inference: a constructor argument that is a known vec/assoc
        // reveals the destination property's container kind even when the
        // promoted param is a bare `array` (lowered to unknown). Retype the
        // property so EmitLlvm's prop-store co-owns the buffer (otherwise
        // the caller's local is freed while the object still points at it).
        // When it changes a property type, re-run inference so the new
        // element type propagates into reads (`foreach $obj->prop as $x`
        // and the subsequent append now see obj elements → rc them).
        $this->rescanTouched = [];
        $this->rescanProps = [];
        $changed = $this->scanCtorPropContainers($module);
        // Second assoc-prop scan now that node types are inferred: a
        // string-keyed store whose key is a property read / method call
        // (`$this->classDecls[$decl->name] = …`) only reveals itself as
        // an assoc once `$decl->name`'s type resolved to string. Without
        // this the property keeps its `[]` vec layout while stores take
        // the assoc path → assoc_cow reads past the 16-byte vec buffer.
        if ($this->scanAssocProps($module)) { $changed = true; }
        if ($changed) {
            $this->rescanPropagating($module, 'assoc_prop');
        }
        // Second pass once capture sites are typed: closure bodies re-infer
        // with their capture locals seeded (see inferFunction) — a captured
        // array/string/obj is now typed, not read as a raw int. Nested closures
        // (curried arrow fns) propagate one capture level per pass — the inner
        // capture is typed only after the enclosing closure's param is seeded —
        // so iterate until the closure return sigs converge (N-level currying
        // needs N passes). Early-break keeps the common shallow case at ~2 passes;
        // the cap bounds a pathological chain (and self-build compile time).
        if ($this->sawClosures) {
            /** @var array<string, bool> $closureFns */
            $closureFns = [];
            foreach ($this->closureNodeByName as $cname => $unused) { $closureFns[$cname] = true; }
            for ($iter = 0; $iter < 8; $iter = $iter + 1) {
                // Convergence is driven by CAPTURE-node types, not return kinds:
                // an inner curried capture flips unknown→cell one level per pass
                // while the enclosing closure's return kind can already look
                // stable — breaking on the return kind stops a pass too early and
                // leaves the deepest capture read raw (boxed value, raw read).
                $before = '';
                foreach ($this->closureNodeByName as $cn) {
                    foreach ($cn->captures as $c) { $before .= $c->type->kind . ','; }
                }
                // Only closure BODIES read a capture's type as their seed; every
                // capture node sits in some function's body and was typed when
                // that function was, so the bodies are the whole of what moves.
                $this->inferFunctionsForScope($module, 'closure_capture', $closureFns);
                $after = '';
                foreach ($this->closureNodeByName as $cn) {
                    foreach ($cn->captures as $c) { $after .= $c->type->kind . ','; }
                }
                if ($before === $after) { break; }
            }
        }
        // {@see scanPropElemFromStores} once more, and it has to be HERE — after
        // the capture convergence above, which is the first point where a
        // closure's captured RECEIVER is typed at all. The scan ran once far
        // earlier, saw `$bag` as `unknown`, could not attribute
        // `$bag->rows[] = $s` to any class, and never looked again — one miss was
        // permanent. The property kept vec[unknown], the closure stored the
        // string pointer raw, the outer read decoded a tagged cell, and `echo`
        // printed the address.
        $guard = 0;
        while ($guard < 4 && $this->scanPropElemFromStores($module)) {
            $this->inferFunctionsForScope($module, 'prop_elem_post_capture');
            $guard = $guard + 1;
        }
        // The by-ref CAPTURE widen once more, for the same reason: the capture
        // convergence above is where a closure body's params are first typed
        // cell, and only then does `$sum += $v` over a captured int become a
        // cell store the outer frame cannot read raw. The earlier run saw the
        // add as `unknown` and found no disagreement; this one sees the cell.
        $guard = 0;
        while ($guard < 4 && $this->scanByRefCaptureWiden($module)) {
            $this->rescanPropagating($module, 'byref_capture_post');
            $guard = $guard + 1;
        }
        // Close the parameter → property → reader hop inside this run. A
        // call-site scan widens a bare-`array` parameter, the parameter's store
        // types the property only in the NEXT run's pre-scan, and the readers
        // of the property move one run later still: one hop per full run, and
        // every hop a whole-module inference. Re-run the two scans here until
        // neither moves, so the next run starts from where this one would end.
        $tailGuard = 0;
        while ($this->closePropHops && $tailGuard < 32) {
            $tailGuard = $tailGuard + 1;
            $moved = false;
            $this->retypedProps = [];
            $this->scanCellElemProps($module);
            if ($this->retypedProps !== []) {
                $this->inferAfterPropScan($module, 'cell_elem_prop_tail');
                $moved = true;
            }
            $this->rescanTouched = [];
            $this->rescanProps = [];
            if ($this->scanCallSiteArrayElems($module)) {
                $this->rescanPropagating($module, 'callsite_array_tail');
                $moved = true;
            }
            if (!$moved) { break; }
        }
        // A static slot's default never belongs to a function: `self::D + [...]` would stay an int `+`.
        foreach ($module->globalDefaults as $gd) {
            if ($gd->kind !== Node::KIND_ADD) { continue; }
            $this->inferFunction(new \Compile\Mir\FunctionDef('__global_default', [], Type::unknown(),
                new Block([new Return_($gd, Type::void())], Type::void())));
        }
        if ($this->ctx !== null && $this->scopeNames === null) { $this->ctx->seeded = true; }
        $module->inferByRefCellElemLocals = $this->byRefCellElemLocals;
        $module->inferByRefAdoptLocals = $this->byRefAdoptLocals;
        $module->inferByRefElemRetyped = $this->byRefElemRetyped;
        $module->inferByRefCaptureCellLocals = $this->byRefCaptureCellLocals;
        $module->inferGlobalVarTypes = $this->globalVarTypes;
        $module->inferByRefCaptureElemLocals = $this->byRefCaptureElemLocals;
        if ($this->scopeNames === null && \Compile\Mir\ShadowDeps::enabled()) { \Compile\Mir\ShadowDeps::observe($module); }
        $module->markPassApplied(self::NAME);
        if (\Compile\Stats::$on) {
            \Compile\Stats::bump('infer.t.pre_scans_ms', \intdiv($tWalk - $tRun, 1000000));
            \Compile\Stats::bump('infer.t.walk_ms', \intdiv($tPost - $tWalk, 1000000));
            \Compile\Stats::bump('infer.t.post_ms', \intdiv(\Compile\Stats::now() - $tPost, 1000000));
            \Compile\Stats::bump('infer.t.runs', 1);
            \Compile\Stats::line('  infer run: pre-scans=' . (string)\intdiv($tWalk - $tRun, 1000000) . 'ms walk='
                . (string)\intdiv($tPost - $tWalk, 1000000) . 'ms post=' . (string)\intdiv(\Compile\Stats::now() - $tPost, 1000000) . 'ms');
        }
        return $module;
    }

    /** @var ?Type running union of return-value types in the current fn body */
    private ?Type $fnReturnUnion = null;
    /** A value return of the function being inferred was a call back into it ({@see InferNodes::inferReturn}). */
    private int $fnSelfReturns = 0;
    private int $fnOtherReturns = 0;
    /** A return reading an untyped recursion was left out of the union in this pass ({@see InferNodes::inferReturn}). */
    private bool $fnRecExcluded = false;
    /** @var array<string, bool> functions whose recursion-free signature did not hold: recursion merged as before */
    private array $recOff = [];
    /** @var array<string, array<string, bool>> plain callees per function, this run ({@see InferNodes::callsBackInto}) */
    private array $recCallees = [];
    /** A value-less `return;` was seen in the function being inferred. */
    private bool $fnBareReturn = false;

    /** @var ?Type accumulated union of the current generator's yield values */
    private ?Type $genValueType = null;
    /** @var ?Type accumulated union of the current generator's explicit keys */
    private ?Type $genKeyType = null;

    /** @var array<string,bool|Type> "Class::prop" → receives a mixed-value elem store,
     *  or the whole cell-element ARRAY type stored into it */
    private array $cellElemPropsFound = [];

    /** @var array<string,string> "Class::prop" → the repr category of its element stores */
    private array $propElemStoreCats = [];

    /**
     * The runtime REPRESENTATION class of a stored element — what the array's
     * repr nibble would have to say. '' for a kind that carries no repr of its
     * own (unknown/cell/void: a cell already self-describes, an unknown makes no
     * claim), so it never counts as a conflict.
     */
    private function elemStoreCategory(Type $t): string
    {
        if ($t->isArray()) { return 'arr'; }
        $k = $t->kind;
        if ($k === Type::KIND_OBJ || $k === Type::KIND_CLOSURE || $k === Type::KIND_UNION) {
            // An enum case rides as an ORDINAL, not a pointer.
            $cn = $t->class ?? '';
            return ($cn !== '' && isset($this->enums[$cn])) ? 'enum' : 'obj';
        }
        if ($k === Type::KIND_STRING) { return 'str'; }
        // Each scalar reads back through its own hint: a raw 0 is int 0, false or
        // null only by what the slot says it holds.
        if ($k === Type::KIND_INT) { return 'int'; }
        if ($k === Type::KIND_FLOAT) { return 'float'; }
        if ($k === Type::KIND_BOOL) { return 'bool'; }
        if ($k === Type::KIND_NULL) { return 'null'; }
        return '';
    }

    private function findCellElemStores(Node $n, string $cls): void
    {
        // A WHOLE-property store of a CELL into an array-hinted slot. The only
        // way a cell reaches such a slot is as a boxed array, and the boxing
        // (boxToCell / a concrete array bound to a `mixed`|`iterable` param)
        // cellifies the ELEMENTS on the way in. So the slot holds cells even
        // though the bare `array` hint erased to unknown — symfony's
        // `$this->aliases = is_array($aliases) ? $aliases : $list;` off an
        // `iterable` param, whose readers then took the raw-element path and
        // handed a boxed string straight to strlen.
        if ($n->kind === Node::KIND_STORE_PROPERTY
            && $n->object->kind === Node::KIND_LOAD_LOCAL
            && $n->object->name === 'this'
            && $n->value->type->kind === Type::KIND_CELL) {
            $cd = $this->classes[$cls] ?? null;
            if ($cd !== null && ($cd->propertyArrayHinted[$n->property] ?? false)) {
                $this->cellElemPropsFound[$cls . '::' . $n->property] = true;
            }
        }
        // A whole-property store of a CELL-ELEMENT ARRAY — a heterogeneous
        // literal default is the common one. It is the strongest statement
        // available about what the slot holds, and without it a single
        // `getStyle(): ?TableCellStyle { return $this->options['style']; }`
        // retyped symfony's `['rowspan' => 1, 'colspan' => 1, 'style' => null]`
        // to vec[TableCellStyle], so the boxed int 1 was rc-retained as an
        // object pointer. The stored type is kept whole so the assoc key shape
        // survives too.
        // Through ANY receiver whose class is known, not only `$this`: a static
        // factory's `$o = new static(); $o->j = $j;` fills the same slot, and
        // left out the slot kept its `list<int>` claim over the boxed words.
        if ($n->kind === Node::KIND_STORE_PROPERTY
            && $n->value->type->isArray()
            && ($n->value->type->element->kind ?? '') === Type::KIND_CELL) {
            $rcls = ($n->object->kind === Node::KIND_LOAD_LOCAL && $n->object->name === 'this')
                ? $cls
                : ($n->object->type->kind === Type::KIND_OBJ ? ($n->object->type->class ?? '') : '');
            $cd = $rcls === '' ? null : ($this->classes[$rcls] ?? null);
            if ($cd !== null && ($cd->propertyArrayHinted[$n->property] ?? false)) {
                $this->cellElemPropsFound[$rcls . '::' . $n->property] = $n->value->type;
            }
        }
        // A whole-property store whose elements are of ANOTHER representation than
        // the slot's concrete element (a nested-array default `['F' => ['a' => 1]]`
        // over a slot an earlier, still-erased `$this->m[$k] += $arr` typed
        // `assoc[string,int]`): no single raw repr describes both, so the slot is
        // a cell channel, as for two differing element stores below.
        if ($n->kind === Node::KIND_STORE_PROPERTY && $n->value->type->isArray()) {
            $ve = $n->value->type->element;
            $rcls = ($n->object->kind === Node::KIND_LOAD_LOCAL && $n->object->name === 'this')
                ? $cls
                : ($n->object->type->kind === Type::KIND_OBJ ? ($n->object->type->class ?? '') : '');
            $cd = $rcls === '' ? null : ($this->classes[$rcls] ?? null);
            $pt = $cd === null ? null : ($cd->propertyTypes[$n->property] ?? null);
            if ($ve !== null && $pt !== null && $pt->isArray() && $pt->element !== null
                && $pt->element->kind !== Type::KIND_CELL && $pt->element->kind !== Type::KIND_UNKNOWN
                && $ve->kind !== Type::KIND_CELL && $ve->kind !== Type::KIND_UNKNOWN
                && $this->elemStoreCategory($ve) !== $this->elemStoreCategory($pt->element)) {
                $this->cellElemPropsFound[$rcls . '::' . $n->property] = true;
            }
        }
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_PROPERTY_ACCESS
                && $se->array->object->kind === Node::KIND_LOAD_LOCAL
                && $se->array->object->name === 'this') {
                $key = $cls . '::' . $se->array->property;
                $vk = $se->value->type->kind;
                // A definitely-mixed stored value (a `mixed` param / cell):
                // the slot holds NaN-boxed cells.
                if ($vk === Type::KIND_CELL) {
                    $this->cellElemPropsFound[$key] = true;
                }
                // Element stores of DIFFERENT representations (append included):
                // no single raw repr can describe the slot, and the runtime repr
                // nibble holds one value — the last store's kind silently
                // overwrote the earlier one, so a reader mis-read every element
                // of the other kind. symfony's Table::addRow appends both a
                // TableSeparator and an array_values() array to `$this->rows`,
                // and `$row instanceof TableSeparator` then read a class id out
                // of an array's length word. Cells are the only honest shape.
                $cat = $this->elemStoreCategory($se->value->type);
                if ($cat !== '') {
                    $prev = $this->propElemStoreCats[$key] ?? '';
                    if ($prev === '') {
                        $this->propElemStoreCats[$key] = $cat;
                    } elseif ($prev !== $cat) {
                        $this->cellElemPropsFound[$key] = true;
                    }
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->findCellElemStores($c, $cls); }
    }

    /**
     * @param array<string, Type> $observed
     * @param array<string, bool> $unusable
     */
    private function collectPropArrayAssigns(Node $n, string $cls, array &$observed, array &$unusable): void
    {
        if ($n->kind === Node::KIND_STORE_PROPERTY) {
            if ($n->object->kind === Node::KIND_LOAD_LOCAL
                && $n->object->name === 'this') {
                $key = $cls . '::' . $n->property;
                $vt = $n->value->type;
                // Only a CONCRETE array shape carries type info; a bare/unknown-
                // element array or a non-array assignment can't seed the slot.
                $ok = $vt->isArray() && $vt->element !== null
                    && $vt->element->kind !== Type::KIND_UNKNOWN;
                if (!$ok) {
                    $unusable[$key] = true;
                } elseif (!isset($observed[$key])) {
                    $observed[$key] = $vt->withoutShape();
                } elseif (!$this->sameElemShape($observed[$key], $vt)) {
                    $unusable[$key] = true;
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectPropArrayAssigns($c, $cls, $observed, $unusable); }
    }

    /**
     * Whether `$t` carries NO element evidence — an `unknown`, or an array whose
     * element is absent/unknown. The shared test for "this slot still needs an
     * element scan": a concrete element must never be overwritten by one.
     */
    private function isErasedArrayType(Type $t): bool
    {
        return $t->kind === Type::KIND_UNKNOWN
            || ($t->isArray()
                && ($t->element === null || $t->element->kind === Type::KIND_UNKNOWN));
    }

    /** Whether `$t` is a concrete element a store can box into a cell slot. */
    /** @var array<string, bool> static cell symbol → a store contradicts its declared element ({@see staticElemContradicted}) */
    private array $staticElemContra = [];

    /** A store of `$vt` into an element of array `$arrT` whose declared element is an array and `$vt` is not (or the reverse). */
    private function staticElemContradicted(Type $arrT, Type $vt): bool
    {
        $ce = $arrT->isArray() ? $arrT->element : null;
        if ($ce === null || $ce->kind === Type::KIND_CELL || $ce->kind === Type::KIND_UNKNOWN || $vt->kind === Type::KIND_CELL || $vt->kind === Type::KIND_UNKNOWN) { return false; }
        return $ce->isArray() !== $vt->isArray();
    }

    private function isBoxablePropElem(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_STRING || $k === Type::KIND_INT
            || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL
            || ($k === Type::KIND_OBJ && $t->class !== null);
    }

    /** @var array<string, bool> `Class::prop` stored through a key not provably an int */
    private array $propElemDynKey = [];

    /**
     * @param array<string, Type> $observed
     * @param array<string, bool> $unusable
     */
    private function collectPropElemStores(Node $n, string $cls, array &$observed, array &$unusable): void
    {
        // A WHOLE-property store of an array is evidence about the elements
        // too: `$this->d = [$id, 'x']; $this->d[] = $int;` holds strings AND an
        // int, and only the appends were counted — the slot became vec[int] and
        // every string read back as a raw pointer. A store whose element type is
        // unknown says nothing usable (the empty literal excepted: it holds none).
        if ($n->kind === Node::KIND_STORE_PROPERTY && $n->value->type->isArray()) {
            $owner = $this->propElemStoreOwner($n->object, $cls);
            if ($owner !== '') {
                $key = $owner . '::' . $n->property;
                $et = $n->value->type->element;
                $emptyLit = $n->value instanceof \Compile\Mir\ArrayLit && \count($n->value->elements) === 0;
                if ($emptyLit) {
                    // holds nothing
                } elseif ($et === null || !$this->isBoxablePropElem($et)) {
                    $unusable[$key] = true;
                } elseif (!isset($observed[$key])) {
                    $observed[$key] = $et;
                } elseif ($observed[$key]->kind !== Type::KIND_CELL
                    && !$this->sameElemShape($observed[$key], $et)) {
                    $observed[$key] = Type::cell();
                }
            }
        }
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_PROPERTY_ACCESS) {
                $owner = $this->propElemStoreOwner($se->array->object, $cls);
                if ($owner === '' && $se->value->kind === Node::KIND_REF_CELL) {
                    // a reference appended through a receiver of no known class (`$GLOBALS['h']->r[] = &$x`): every
                    // class declaring the property may be it, and a reference lives in a cell element only
                    foreach ($this->classes as $cn => $cd) {
                        if (\in_array($se->array->property, $cd->propertyNames, true)) {
                            $observed[$cn . '::' . $se->array->property] = Type::cell();
                        }
                    }
                }
                if ($owner !== '') {
                    $key = $owner . '::' . $se->array->property;
                    $vt = $se->value->type;
                    // A key that is not provably an int: the slot is no list, whatever its values say.
                    if ($se->index->kind !== Node::KIND_NULL_CONST && $se->index->type->kind !== Type::KIND_INT) {
                        $this->propElemDynKey[$key] = true;
                    }
                    if (!$this->isBoxablePropElem($vt)) {
                        $unusable[$key] = true;
                    } elseif (!isset($observed[$key])) {
                        $observed[$key] = $vt;
                    } elseif ($observed[$key]->kind !== Type::KIND_CELL
                        && !$this->sameElemShape($observed[$key], $vt)) {
                        $observed[$key] = Type::cell();
                    }
                }
            } elseif ($se->array->kind === Node::KIND_ARRAY_ACCESS) {
                // A NESTED element write `$this->g[$i][$j] = v` (any depth >= 2)
                // proves the prop's element is itself an ARRAY. Walk the
                // array-access chain to its root; if it roots at a property, that
                // prop holds nested arrays — type its element a CELL so a read-back
                // (`$this->g[$i]`, and every deeper level, which is then a cell of
                // cells) runtime-dispatches (is_array/var_dump/gettype) and the
                // inner arrays are stored TAGGED, not raw pointers read as int.
                // An SPL backing slot (`$this->__s[$key] = v`) is a DEPTH-1 write
                // (array = property_access, handled above) so it never roots here
                // and stays raw — the flat key/index buffer must not be boxed. A
                // chain rooted at a local (`$a[$i][$j] = v`) is handled elsewhere.
                $root = $se->array;
                while ($root->kind === Node::KIND_ARRAY_ACCESS) { $root = $root->array; }
                if ($root->kind === Node::KIND_PROPERTY_ACCESS) {
                    $owner = $this->propElemStoreOwner($root->object, $cls);
                    if ($owner !== '') {
                        $observed[$owner . '::' . $root->property] = Type::cell();
                    }
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectPropElemStores($c, $cls, $observed, $unusable); }
    }

    /**
     * Element stores into a static property (`B::$xs[] = v`), keyed by the cell
     * symbol. The counterpart of {@see collectPropElemStores} for statics —
     * see {@see scanStaticPropElemFromStores}.
     *
     * @param array<string, Type> $observed
     * @param array<string, bool> $unusable
     * @param array<string, bool> $refStored
     */
    private function collectStaticPropElemStores(Node $n, array &$observed, array &$unusable, array &$refStored): void
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_STATIC_PROP) {
                $key = $se->array->global;
                $vt = $se->value->type;
                if ($se->value->kind === Node::KIND_REF_CELL) {
                    // `self::$c[$a] = &self::$c[$b]`: a REF lives only in a cell element, whatever the other stores hold
                    $refStored[$key] = true;
                    $observed[$key] = Type::cell();
                } elseif ($this->staticElemContradicted($se->array->type, $vt)) {
                    // the docblock's element (`array<string, array<string, mixed>>`) is not what the program stores (null, an
                    // object): the claim is dropped, the element is a cell
                    $this->staticElemContra[$key] = true;
                    $refStored[$key] = true;
                    $observed[$key] = Type::cell();
                } elseif (!$this->isBoxablePropElem($vt)) {
                    $unusable[$key] = true;
                } elseif (!isset($observed[$key])) {
                    $observed[$key] = $vt;
                } elseif ($observed[$key]->kind !== Type::KIND_CELL
                    && !$this->sameElemShape($observed[$key], $vt)) {
                    $observed[$key] = Type::cell();
                }
            } elseif ($se->array->kind === Node::KIND_ARRAY_ACCESS) {
                // A NESTED write `static::$cache[$k][$j] = v` proves the static's
                // element is itself an array — a cell, as for an instance
                // property ({@see collectPropElemStores}). Unseen, another
                // write typed the element `string` and the nested read-back
                // (`isset($cache[$k][$j])`) indexed a string
                // (Illuminate\Support\Str::$snakeCache).
                $root = $se->array;
                while ($root->kind === Node::KIND_ARRAY_ACCESS) { $root = $root->array; }
                if ($root->kind === Node::KIND_STATIC_PROP) { $observed[$root->global] = Type::cell(); }
            }
        }
        // `$e = &self::$cache[$k]` / a by-ref argument `f(self::$cache[$k])`: a REF taken of an element lives only in a
        // cell element (ClassExistenceResource::$existsCache)
        $refLv = $n instanceof \Compile\Mir\RefAddr_ ? $n->lvalue : ($n instanceof \Compile\Mir\RefCell_ ? $n->refSource : null);
        if ($refLv !== null && $refLv->kind === Node::KIND_ARRAY_ACCESS) {
            $root = $refLv;
            while ($root->kind === Node::KIND_ARRAY_ACCESS) { $root = $root->array; }
            if ($root->kind === Node::KIND_STATIC_PROP) {
                $refStored[$root->global] = true;
                $observed[$root->global] = Type::cell();
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectStaticPropElemStores($c, $observed, $unusable, $refStored); }
    }

    /**
     * Class whose property an element store targets: `$this->p[] = v` inside a
     * method of C → C; `$o->p[] = v` through a receiver typed `obj<D>` → D (any
     * function, including a free one / top-level main).
     *
     * Without the typed-receiver arm the scan only ever saw `$this->` stores, so
     * a property filled from OUTSIDE its class (`$b->xs[] = "a"`) kept an ERASED
     * element — and the read then guessed a repr, printing string elements as
     * garbage floats (`implode` → `2.1e-314`).
     */
    private function propElemStoreOwner(Node $obj, string $cls): string
    {
        if ($obj->kind === Node::KIND_LOAD_LOCAL && $obj->name === 'this') { return $cls; }
        $t = $obj->type;
        if ($t->kind === Type::KIND_OBJ && $t->class !== null) { return $t->class; }
        return '';
    }

    private function findPropReturns(Node $n, string $cls, Type $rt): void
    {
        if ($n->kind === Node::KIND_RETURN) {
            $rv = $n->value;
            if ($rv !== null && $rv->kind === Node::KIND_ARRAY_ACCESS) {
                $aa = $rv;
                if ($aa->array->kind === Node::KIND_PROPERTY_ACCESS
                    && $aa->index->kind !== Node::KIND_NULL_CONST) {
                    if ($aa->array->object->kind === Node::KIND_LOAD_LOCAL
                        && $aa->array->object->name === 'this') {
                        // Two getters over one property that disagree (`bool
                        // visible()` and `array command()` both reading
                        // `$this->data[…]`) say its elements are MIXED, not
                        // whichever getter came last.
                        $key = $cls . '::' . $aa->array->property;
                        $prev = $this->propReturnsFound[$key] ?? null;
                        $this->propReturnsFound[$key] = ($prev === null || $prev->toString() === $rt->toString())
                            ? $rt : Type::cell();
                        $ik = $aa->index->type->kind;
                        $kk = $ik === Type::KIND_STRING ? 's' : ($ik === Type::KIND_INT ? 'i' : 'm');
                        $pk = $this->propReturnsKeyKind[$key] ?? $kk;
                        $this->propReturnsKeyKind[$key] = $pk === $kk ? $kk : 'm';
                    }
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->findPropReturns($c, $cls, $rt); }
    }

    /**
     * Refine `array`/vec-unknown params to vec[string] from in-body usage.
     * @var array<string, string> element-local name → owning param name
     */
    private array $elemLocalOf = [];

    /** @var array<string, bool> param names promoted to cell (this fn) */
    private array $cellSinkParams = [];
    /** @var array<string, bool> cell ("mixed") property names of the receiver */
    private array $cellPropNames = [];

    /** @param array<string,int> $cand */
    private function collectCellSinkParams(Node $n, array $cand): void
    {
        if ($n->kind === Node::KIND_STORE_PROPERTY) {
            if ($n->object->kind === Node::KIND_LOAD_LOCAL
                && $n->object->name === 'this'
                && $n->value->kind === Node::KIND_LOAD_LOCAL
                && isset($this->cellPropNames[$n->property])) {
                $vn = $n->value->name;
                if (isset($cand[$vn])) { $this->cellSinkParams[$vn] = true; }
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectCellSinkParams($c, $cand); }
    }

    private function isUnknownArrayElem(Type $t): bool
    {
        if ($t->kind === Type::KIND_UNKNOWN) { return true; }
        if ($t->isVec()) {
            $e = $t->element;
            return $e === null || $e->kind === Type::KIND_UNKNOWN;
        }
        return false;
    }

    /**
     * Whether an array type carries no usable element type.
     *
     * Deliberately NOT {@see isUnknownArrayElem}: that one answers true for a
     * bare KIND_UNKNOWN and only inspects a VEC, so an assoc built from `[]`
     * slipped past it. This asks one question about either shape.
     */
    private function arrayElemUnknown(Type $t): bool
    {
        if (!$t->isArray()) { return false; }
        $e = $t->element;
        return $e === null || $e->kind === Type::KIND_UNKNOWN;
    }

    /** @param array<string,int> $cand */
    private function collectElemLocals(Node $n, array $cand): void
    {
        if ($n->kind === Node::KIND_STORE_LOCAL) {
            $sl = $n;
            $v = $sl->value;
            if ($v->kind === Node::KIND_ARRAY_ACCESS) {
                $aa = $v;
                if ($aa->array->kind === Node::KIND_LOAD_LOCAL
                    && $aa->index->kind !== Node::KIND_NULL_CONST) {
                    $arrName = $aa->array->name;
                    if (isset($cand[$arrName])) {
                        $this->elemLocalOf[$sl->name] = $arrName;
                    }
                }
            }
        } elseif ($n->kind === Node::KIND_FOREACH) {
            // `foreach ($param as $v)` — the value var carries an element.
            $fe = $n;
            if ($fe->array->kind === Node::KIND_LOAD_LOCAL) {
                $arrName = $fe->array->name;
                if (isset($cand[$arrName])) {
                    $this->elemLocalOf[$fe->valueVar] = $arrName;
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectElemLocals($c, $cand); }
    }

    /**
     * @param array<string,int> $cand
     */
    private function detectStringElemUse(Node $n, array $cand): void
    {
        $k = $n->kind;
        if ($k === Node::KIND_CMP) {
            $lp = $this->paramOfElemRef($n->left, $cand);
            $rp = $this->paramOfElemRef($n->right, $cand);
            if ($lp !== '' && $this->isStringOperand($n->right)) { $this->strParamsFound[$lp] = true; }
            if ($rp !== '' && $this->isStringOperand($n->left))  { $this->strParamsFound[$rp] = true; }
        } elseif ($k === Node::KIND_CONCAT) {
            $lp = $this->paramOfElemRef($n->left, $cand);
            $rp = $this->paramOfElemRef($n->right, $cand);
            if ($lp !== '') { $this->strParamsFound[$lp] = true; }
            if ($rp !== '') { $this->strParamsFound[$rp] = true; }
        } elseif ($k === Node::KIND_CAST) {
            // A SUBSCRIPT of an element (`$x[$i]`, $x an element-local) is no
            // evidence either way: a string offset and a list-of-tuples read
            // look the same. It used to guess vec[string], and a guess no call
            // site refutes (the argument arrives erased through an interface)
            // is final — sebastian/diff's `foreach ($diff as $entry) { if (0
            // === $entry[1]) …` read every `[line, type]` tuple as a string,
            // so `$entry[1]` was a char and php-cs-fixer --diff printed one
            // empty hunk. A STRING key was already known to prove an array
            // (symfony's `$namespace['id']`).
            //
            // `(string)$elem` — the element is used in a string context.
            if ($n->target === 'string') {
                $p = $this->paramOfElemRef($n->operand, $cand);
                if ($p !== '') { $this->strParamsFound[$p] = true; }
            }
        } elseif ($k === Node::KIND_CALL) {
            if ($this->isStringArgBuiltin($n->function)) {
                foreach ($n->args as $a) {
                    $p = $this->paramOfElemRef($a, $cand);
                    if ($p !== '') { $this->strParamsFound[$p] = true; }
                }
            }
        }
        foreach (Walk::children($n) as $c) { $this->detectStringElemUse($c, $cand); }
    }

    /** Param name if `$node` is a param-element ref (`$elemLocal` or
     * `$param[$i]`), else ''. @param array<string,int> $cand */
    private function paramOfElemRef(Node $node, array $cand): string
    {
        if ($node->kind === Node::KIND_LOAD_LOCAL) {
            $nm = $node->name;
            return $this->elemLocalOf[$nm] ?? '';
        }
        if ($node->kind === Node::KIND_ARRAY_ACCESS) {
            $aa = $node;
            // A STRING key reads one field of a record, and a record's fields
            // differ: `$e['type'] . '_'` proves nothing about `$e['static']`,
            // which the vec[string] guess then read as a string pointer
            // (php-cs-fixer's OrderedClassElementsFixer::getTypePosition).
            if ($aa->array->kind === Node::KIND_LOAD_LOCAL
                && $aa->index->kind !== Node::KIND_NULL_CONST
                && !$this->isStringOperand($aa->index)) {
                $nm = $aa->array->name;
                if (isset($cand[$nm])) { return $nm; }
            }
        }
        return '';
    }

    private function isStringOperand(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_STRING_CONST) { return true; }
        if ($k === Node::KIND_CONCAT) { return true; }
        return $n->type->kind === Type::KIND_STRING;
    }

    private function isStringArgBuiltin(string $fn): bool
    {
        $pos = \strrpos($fn, '\\');
        $bare = $pos === false ? $fn : \substr($fn, $pos + 1);
        $bare = \strtolower($bare);
        return $bare === 'substr' || $bare === 'strlen' || $bare === 'strpos'
            || $bare === 'strcspn'
            || $bare === 'str_contains' || $bare === 'str_starts_with'
            || $bare === 'str_ends_with' || $bare === 'trim' || $bare === 'ltrim'
            || $bare === 'rtrim' || $bare === 'strtolower' || $bare === 'strtoupper';
    }

    /** `Owner__method` for the class in `$class`'s parent chain that declares
     *  `$method`; `$class__method` when none does — a name no candidate has. */
    /** `fn#idx` names a by-ref param. */
    private function byRefParamKey(string $key): bool
    {
        $cut = \strrpos($key, '#');
        if ($cut === false) { return false; }
        $fn = $this->fnByName[\substr($key, 0, $cut)] ?? null;
        $p = $fn === null ? null : ($fn->params[(int)\substr($key, $cut + 1)] ?? null);
        return $p !== null && $p->byRef;
    }

    /** `fn#idx` names a by-value docblock element claim ({@see \Compile\Mir\Param::$docElemClaim}) on the native backend. */
    private function nativeClaimStands(string $key): bool
    {
        if (\Manticore\CompileArgs::$backend !== 'native') { return false; }
        $cut = \strrpos($key, '#');
        if ($cut === false) { return false; }
        $fn = $this->fnByName[\substr($key, 0, $cut)] ?? null;
        $p = $fn === null ? null : ($fn->params[(int)\substr($key, $cut + 1)] ?? null);
        return $p !== null && $p->docElemClaim && !$p->byRef && !$p->variadic;
    }

    private function declaringFn(string $class, string $method): string
    {
        $owner = $this->resolveMethodClass($class, $method);
        return ($owner !== '' ? $owner : $class) . '__' . $method;
    }

    /** The late-static-binding clone an inherited call through `$scope` lands
     *  in (`Owner__m__lsbScope`, {@see EmitLlvmObjects::lsbTarget}), or '' when
     *  the scope declares the method itself. The clone is a function of its
     *  own, with its own params, and its call sites are these. */
    private function lsbFn(string $fnName, string $scope, string $method): string
    {
        return $fnName === $scope . '__' . $method ? '' : $fnName . '__lsb' . $scope;
    }

    /**
     * @param array<string,bool> $cand
     * @param array<string,Type> $observed
     * @param array<string,bool> $conflict
     * @param array<string,Type> $assocKey
     * @param array<string,string> $shape
     * @param array<string,bool> $sawCell
     * @param array<string,bool> $erasedArg
     */
    private function collectCallArgElems(Node $n, array &$observed, array &$conflict, array &$assocKey, array &$shape, array &$sawCell, array &$erasedArg): void
    {
        $this->callArgElemsAt($n, $observed, $conflict, $assocKey, $shape, $sawCell, $erasedArg);
        foreach (Walk::children($n) as $ch) {
            $this->collectCallArgElems($ch, $observed, $conflict, $assocKey, $shape, $sawCell, $erasedArg);
        }
    }

    /**
     * The per-node step of {@see collectCallArgElems}: one call site. Reads the
     * node, its arguments and live tables only, so it replays exactly over a
     * cached pre-order list of call nodes ({@see bodyNodesOf}).
     * @param array<string,bool> $cand
     * @param array<string,Type> $observed
     * @param array<string,bool> $conflict
     * @param array<string,Type> $assocKey
     * @param array<string,string> $shape
     * @param array<string,bool> $sawCell
     * @param array<string,bool> $erasedArg
     */
    private function callArgElemsAt(Node $n, array &$observed, array &$conflict, array &$assocKey, array &$shape, array &$sawCell, array &$erasedArg): void
    {
        // Resolve the target function name + a param-index base for each call
        // flavor. A free/static call's arg `i` maps to param `i`; an INSTANCE
        // method's args are offset by 1 (param 0 is `this`). A method whose
        // receiver class is erased simply won't match a candidate. An INHERITED
        // method or ctor is keyed by the class that DECLARES it (the fn is
        // `Parent__m`): keyed by the receiver it matched nothing, and the
        // param's doc claim stood over whatever that site handed it.
        $fnName = '';
        $args = null;
        $base = 0;
        $lsbFn = '';
        if ($n->kind === Node::KIND_CALL) {
            $fnName = $n->function;
            $args = $n->args;
        } elseif ($n->kind === Node::KIND_METHOD_CALL) {
            $mc = $n;
            $cls = $mc->object->type->class ?? '';
            if ($cls !== '') { $fnName = $this->declaringFn($cls, $mc->method); $lsbFn = $this->lsbFn($fnName, $cls, $mc->method); $args = $mc->args; $base = 1; }
        } elseif ($n->kind === Node::KIND_STATIC_CALL) {
            $sc = $n;
            if ($sc->class !== '') { $fnName = $this->declaringFn($sc->class, $sc->method); $lsbFn = $this->lsbFn($fnName, $sc->class, $sc->method); $args = $sc->args; }
        } elseif ($n->kind === Node::KIND_NEW_OBJ) {
            // `new C(…)` is a call site of the ctor like any other. Missed, a
            // ctor's doc-typed `list<int> $j` never saw the `vec[cell]` that
            // `range()` hands it and kept its raw claim over a cell-hinted
            // buffer: `array_shift($q->j)` answered the NaN-boxed word.
            $no = $n;
            if ($no->class !== '') { $fnName = $this->declaringFn($no->class, '__construct'); $lsbFn = $this->lsbFn($fnName, $no->class, '__construct'); $args = $no->args; $base = 1; }
        }
        if ($args !== null) {
            /** @var \Compile\Mir\Node[] $argl */
            $argl = $args;
            $i = 0;
            foreach ($argl as $a) {
                // `f(...$xs)`: the pack is no argument of its own — which params its
                // elements reach is a run-time split (keys, length), so the site
                // observes none of them. Read as the argument at this index, the
                // pack's ARRAY type refined the first param to an array of arrays.
                if ($a->kind === Node::KIND_SPREAD) {
                    foreach ([$fnName, $lsbFn] as $sf) {
                        if ($sf === '') { continue; }
                        $pre = $sf . '#';
                        foreach ($this->candKeysWithPrefix($this->callArgCand, $pre) as $ck) {
                            if ((int)\substr($ck, \strlen($pre)) >= $base + $i) {
                                $conflict[$ck] = true;
                                $erasedArg[$ck] = true;
                                unset($observed[$ck]);
                            }
                        }
                    }
                    break;
                }
                $key = $fnName . '#' . (string)($base + $i);
                if ($lsbFn !== '' && isset($this->callArgCand[$lsbFn . '#' . (string)($base + $i)])) { $key = $lsbFn . '#' . (string)($base + $i); }
                $i = $i + 1;
                if (!isset($this->callArgCand[$key]) || isset($conflict[$key])) { continue; }
                // A NULL at a by-ref param is its omitted default (php passes no
                // literal by reference): no argument, nothing to observe. Read as
                // one, it conflicted and masked every later site — a cell-floor
                // `$m` included, so `?array &$m = null` stayed `unknown`.
                if ($a->kind === Node::KIND_NULL_CONST && $this->byRefParamKey($key)) { $this->omittedRefSites[$key] = true; continue; }
                // A synthesized dispatcher (an invoke trampoline, a callable arm) hands on an element of its
                // `mixed[]` argument pack: a cell by construction, says nothing about the callee's callers, and is
                // conformed to the parameter at the call ({@see EmitLlvmCalls::trampCellArrayArg}). As a site it
                // floored every array parameter of every method once a module had one dynamic method call, and
                // each direct caller then rebuilt its array as cells per call. A BY-REF parameter still counts:
                // the callee writes the caller's buffer, which a conformed copy would not carry back.
                if (!$this->byRefParamKey($key) && \Compile\Mir\Passes\TrampolineSynth::isSynthReturn($this->callArgScanFn)) { continue; }
                // A self-recursive / forwarded arg whose OWN element type is
                // still unknown (a recursive `f($a,...)` passing its own bare
                // `array` param, or a vec[unknown]) carries NO element info — it
                // IS the type being inferred. Skip it instead of conflicting:
                // counting the param's own unresolved state as a conflict would
                // poison a concrete observation from another call site. (Recursive
                // quicksort's `&$a` erased to int → `<` compiled as an integer
                // compare on string pointers; see preserve_known_type_principle.)
                // Only a forwarded CANDIDATE param is deferred — resolved after
                // collection by what that param resolves to. Any other erased
                // arg (a bare-`array` property, a call result) is a site whose
                // elements nobody can see: skipping it let a sibling site's
                // concrete element stand for it.
                if ($this->isUnknownArrayElem($a->type)) {
                    // An empty `[]` has no element to disagree with.
                    if ($a->kind === Node::KIND_ARRAY_LIT && $a instanceof \Compile\Mir\ArrayLit
                        && \count($a->elements) === 0) { continue; }
                    $srcIdx = $a->kind === Node::KIND_LOAD_LOCAL ? ($this->callArgScanParams[$a->name] ?? -1) : -1;
                    $srcKey = $srcIdx >= 0 ? $this->callArgScanFn . '#' . (string)$srcIdx : '';
                    if ($srcKey !== '' && isset($this->callArgCand[$srcKey])) {
                        $this->callArgForward[$key][] = $srcKey;
                        continue;
                    }
                    $conflict[$key] = true;
                    $erasedArg[$key] = true;
                    unset($observed[$key]);
                    continue;
                }
                $isAssoc = $a->type->isAssoc();
                // A CELL-KEYED array (a mixed int+string key literal, or a
                // buffer rebuilt through a cell-keyed `$o[$k]=…`) reports
                // isAssoc() FALSE — that predicate is string-key-only — AND
                // isVec() true, so it used to be collected as a plain vec and
                // the refinement rebuilt `Type::vec(elem)`, DROPPING the key.
                // The callee's foreach then read a tagged key off the raw i64
                // channel. Carry the key like an assoc does, under its own
                // shape letter so a cell-keyed and a string-keyed site still
                // conflict instead of silently agreeing.
                $isCellKey = !$isAssoc && $a->type->isArray()
                    && $a->type->key !== null
                    && $a->type->key->kind === Type::KIND_CELL;
                // An ASSOC arg refines the param to assoc[K,V] — but ONLY for a
                // NUMERIC value (int/float/bool). A string/cell value stays out:
                // a bare-`array` param that also holds a callable name / mixed is
                // widely used in the compiler's own call machinery, and retyping
                // it assoc there mis-reads the name (a self-host FCC regression).
                if ($isAssoc) {
                    $ve = $a->type->element;
                    $vk = $ve === null ? '' : $ve->kind;
                    if ($vk !== Type::KIND_INT && $vk !== Type::KIND_FLOAT
                        && $vk !== Type::KIND_BOOL) { $conflict[$key] = true; continue; }
                } elseif (!$a->type->isVec()) {
                    // A bare CELL argument is an array whose element repr this
                    // site cannot show — and it is NOT evidence for the concrete
                    // refinement another site gave. Record the CELL FLOOR (the
                    // same ground truth a vec[cell] arg records below): the param
                    // resolves to a cell element, this site's body reads tags,
                    // and Monomorphize clones each CONCRETE site off it. Without
                    // the floor the param kept a sibling's `assoc[string,int]`
                    // and this site's boxed values were read as raw ints — the
                    // shape a specialized caller produces when it forwards its
                    // own erased element (`wrap$mono$…(assoc[string,cell])`
                    // calling `build($v)`).
                    //
                    // Natively a docblock element claim is not floored by a bare cell: the call converts the cell's
                    // array to the claimed class at the site ({@see \Compile\Native\LowerCells::cellArg}, a TypeError
                    // when it breaks the claim), so the claim stands for every typed site. Floored, one nullable
                    // array (`array_pop` of a list of arrays is a cell natively) re-typed a whole recursive group of
                    // `array<string, int>` signatures to cell elements, and each typed caller then converted its
                    // buffer at every call (Flow\Forward: 1.4 GB of per-node copies in the native-built compiler).
                    if ($a->type->kind === Type::KIND_CELL && !$this->nativeClaimStands($key)) { $sawCell[$key] = true; }
                    $conflict[$key] = true; continue;
                }
                // All call sites must agree on the shape (all vec, or all assoc
                // with the same key type).
                $sh = $isAssoc ? 'a' : ($isCellKey ? 'c' : 'v');
                if (isset($shape[$key]) && $shape[$key] !== $sh) {
                    unset($observed[$key]); $conflict[$key] = true; continue;
                }
                if ($isAssoc || $isCellKey) {
                    $kt = $a->type->key ?? Type::string_();
                    if (isset($assocKey[$key]) && $assocKey[$key]->kind !== $kt->kind) {
                        unset($observed[$key]); $conflict[$key] = true; continue;
                    }
                    $assocKey[$key] = $kt;
                }
                $shape[$key] = $sh;
                $elem = $a->type->element;
                $ek = $elem === null ? '' : $elem->kind;
                // Scalar elements refine to vec[T]; a CELL element (a
                // heterogeneous literal `[42,"x",3]` → vec[cell], every element
                // box_*'d) refines to vec[cell] so `$a[$i]` reads a tagged cell
                // and the return stays a cell (a consumer dispatches by tag
                // instead of box_int'ing a boxed string back to int(ptr)). The
                // P3 $cell fallback for genuinely-heterogeneous args.
                // A NESTED array element (vec[vec[T]] / vec[assoc]) refines too,
                // so `$b[$i][$j]` carries the inner type instead of erasing to
                // unknown — without this a nested float read is compiled as an
                // integer op on the raw double bits (see nbody).
                // An OBJ element refines too. Without it a bare-`array` param fed
                // an object array kept its element UNKNOWN, so a `mixed` return
                // of a local holding one boxed the raw handle by GUESSING int —
                // `gettype()` said "integer" for both an object and null. The
                // scalar elements already worked precisely BECAUSE they refine
                // here (int → cell via nullBoxesWith, string → `?string`); this
                // puts objects on the same, already-correct path instead of
                // trying to recover the repr at the return boundary.
                $nested = $elem !== null && $elem->isArray();
                $refinable = $ek === Type::KIND_STRING || $ek === Type::KIND_INT
                    || $ek === Type::KIND_FLOAT || $ek === Type::KIND_BOOL
                    || $ek === Type::KIND_CELL || $ek === Type::KIND_OBJ || $nested;
                // NOT a disagreement — an argument whose element cannot be
                // OBSERVED at all (an erased array out of another erased
                // channel). Recorded apart from $conflict because the two
                // want opposite treatment: a caller passing an already-erased
                // array cannot re-encode its elements, so a param one of these
                // reaches must keep whatever repr its callers already speak.
                if (!$refinable) { $conflict[$key] = true; $erasedArg[$key] = true; continue; }
                // A heterogeneous vec[cell] arg (element boxed by nature) records
                // that this param has a CELL floor — even if a differing concrete
                // observation later marks $conflict and unsets $observed. cell is
                // the join of every element repr, so the refiner resolves such a
                // param to vec[cell] (the cell site reads cells; Monomorphize
                // clones each concrete site off it) rather than keeping a body
                // guess that misreads the boxed slots as raw pointers (m8).
                if ($ek === Type::KIND_CELL) { $sawCell[$key] = true; }
                if (!isset($observed[$key])) { $observed[$key] = $elem; }
                elseif (!$this->sameElemShape($observed[$key], $elem)) { unset($observed[$key]); $conflict[$key] = true; }
            }
        }
    }

    /** Record the names bound by a global-backed StaticLocalDecl_ (cell `@g_*`)
     *  in this function body.
     *  @param array<string,bool> $active */
    private function collectGlobalBacked(Node $n, array &$active): void
    {
        if ($n->kind === Node::KIND_STATIC_LOCAL_DECL) {
            if (\str_starts_with($n->cell, '@g_')) { $active[$n->name] = true; }
        }
        foreach (Walk::children($n) as $ch) {
            $this->collectGlobalBacked($ch, $active);
        }
    }

    /** Join the value type of every `StoreLocal` into an active global name,
     *  and the ELEMENT type of every element store (`$g[] = v` / `$g[$k] = v`)
     *  into `$elems`, with its key shape in `$strKey`.
     *  @param array<string,bool> $active
     *  @param array<string,Type> $observed
     *  @param array<string,Type> $elems
     *  @param array<string,bool> $elemBad
     *  @param array<string,bool> $strKey
     *  @param array<string,Type> $elemAll "name#kind" → one element type
     *         stored under that kind, EVERY store included (cell and array
     *         values too, which `$elems` leaves out)
     *  @param array<string,string> $aliasOf a reference alias (`$t = &$g`,
     *    chained) → the module cell's name: a store through it is the cell's */
    private function collectGlobalStoreTypes(Node $n, array $active, array &$observed, array &$elems, array &$elemBad, array &$strKey, array &$elemAll, array &$aliasOf): void
    {
        if ($n->kind === Node::KIND_REF_ALIAS) {
            $ra = $n;
            $src = $aliasOf[$ra->source] ?? $ra->source;
            if (isset($active[$src])) { $aliasOf[$ra->target] = $src; }
        } elseif ($n->kind === Node::KIND_STORE_LOCAL) {
            $s = $n;
            $gname = $aliasOf[$s->name] ?? $s->name;
            // A self-store (`$x = $x`) is a merge shadow planMergeShadow planted,
            // not a definition: its value is the slot's own hard-lowered `int`,
            // and joining that with the real store (`string ∪ int` → unknown)
            // erased the seed the scan exists to find.
            $selfStore = $s->value->kind === Node::KIND_LOAD_LOCAL && $s->value->name === $s->name;
            if (isset($active[$gname]) && !$selfStore) {
                // A store NODE typed cell over a concrete value BOXES it (a
                // reference-taken or loop-rekinded name): the slot receives a
                // cell, whatever the value's own type says.
                $t = $s->type->kind === Type::KIND_CELL ? Type::cell() : $s->value->type;
                $tk = $t->kind;
                if ($tk !== Type::KIND_UNKNOWN) {
                    $observed[$gname] = isset($observed[$gname])
                        ? $this->unionTypes($observed[$gname], $t)
                        : $t;
                }
            }
        } elseif ($n->kind === Node::KIND_STORE_STATIC_PROP && \str_starts_with($n->global, '@g_')) {
            // `$GLOBALS['x'] = v` stores straight into the module cell, so a
            // `global $x` elsewhere must type from it: with no top-level `$x = …`
            // the decl stayed its hard-lowered `int` and read the array as a number.
            $gname = \substr($n->global, 3);
            $vt = $n->value->type;
            if (isset($this->mainGlobalNames[$gname]) && $vt->kind !== Type::KIND_UNKNOWN) {
                $observed[$gname] = isset($observed[$gname]) ? $this->unionTypes($observed[$gname], $vt) : $vt;
            }
        } elseif ($n->kind === Node::KIND_STORE_ELEMENT) {
            // `global $g; $g[] = v` is a STORE_ELEMENT, not a StoreLocal, so the
            // join above never saw it: an array global filled only by element
            // stores kept an ERASED element and the read guessed a repr (implode
            // over a string global printed `2.1e-314`). Collect the element here.
            $se = $n;
            if ($se->array->kind === Node::KIND_LOAD_LOCAL && isset($active[$se->array->name])) {
                $name = $se->array->name;
                $vt = $se->value->type;
                if ($vt->kind !== Type::KIND_UNKNOWN) { $elemAll[$name . '#' . $vt->kind] = $vt; }
                // The KEY decides vec-vs-assoc. A string key makes an
                // assoc[string,T]; typing it a vec would read each string key as
                // an int index and render it as its pointer (`4343328072=v`).
                // A key that is neither a plain append nor a string/int is the
                // generic dynamic case — leave the whole global to the existing
                // machinery rather than guess a container shape.
                $isAppend = $se->index->kind === Node::KIND_NULL_CONST;
                if (!$isAppend) {
                    if ($this->isStringKey($se->index)) {
                        $strKey[$name] = true;
                    } elseif ($se->index->type->kind !== Type::KIND_INT) {
                        $elemBad[$name] = true;
                    }
                }
                if (!$this->isBoxablePropElem($vt)) {
                    $elemBad[$name] = true;
                } elseif (!isset($elems[$name])) {
                    $elems[$name] = $vt;
                } elseif ($elems[$name]->kind !== Type::KIND_CELL
                    && !$this->sameElemShape($elems[$name], $vt)) {
                    $elems[$name] = Type::cell();
                }
            }
        }
        foreach (Walk::children($n) as $ch) {
            $this->collectGlobalStoreTypes($ch, $active, $observed, $elems, $elemBad, $strKey, $elemAll, $aliasOf);
        }
    }

    /**
     * Observe the type each call site passes to a candidate by-ref param.
     * Only a plain lvalue (LoadLocal) is a valid by-ref arg; a cell/unknown
     * arg carries no info (skip, don't conflict). Differing concrete types
     * conflict → the param stays a cell.
     *
     * @param array<string,bool> $cand
     * @param array<string,Type> $observed
     * @param array<string,bool> $conflict
     */
    private function collectRefArgTypes(Node $n, array $cand, array &$observed, array &$conflict): void
    {
        if ($n->kind === Node::KIND_CALL) {
            $c = $n;
            $i = 0;
            foreach ($c->args as $a) {
                // `f(...$xs)`: the pack is no argument of its own; its elements
                // reach this param and every later one, each a cell. The pack's
                // ARRAY type typed `&$x` an array, and `$x++` then wrote nothing.
                if ($a->kind === Node::KIND_SPREAD) {
                    $pre = $c->function . '#';
                    foreach ($cand as $ck => $_) {
                        if (\str_starts_with($ck, $pre) && (int)\substr($ck, \strlen($pre)) >= $i) {
                            unset($observed[$ck]);
                            $conflict[$ck] = true;
                        }
                    }
                    break;
                }
                $key = $c->function . '#' . (string)$i;
                $i = $i + 1;
                if (!isset($cand[$key]) || isset($conflict[$key])) { continue; }
                $tk = $a->type->kind;
                if ($tk === Type::KIND_CELL || $tk === Type::KIND_UNKNOWN) { continue; }
                if (!isset($observed[$key])) { $observed[$key] = $a->type; }
                elseif (!$this->sameElemShape($observed[$key], $a->type)) {
                    unset($observed[$key]);
                    $conflict[$key] = true;
                }
            }
        }
        foreach (Walk::children($n) as $ch) {
            $this->collectRefArgTypes($ch, $cand, $observed, $conflict);
        }
    }

    /** Two observed call-site element types agree for refinement: same kind,
     *  and for a nested array the one-level-deeper element kind matches too
     *  (so vec[float] and vec[int] conflict instead of merging). */
    private function sameElemShape(Type $a, Type $b): bool
    {
        if ($a->kind !== $b->kind) { return false; }
        // Two OBJ elements agree only for the SAME class — kind alone would let
        // vec[obj<A>] and vec[obj<B>] merge into whichever was observed first
        // and hand the callee the wrong layout. Only load-bearing now that an
        // OBJ element is refinable at all.
        if ($a->kind === Type::KIND_OBJ) { return ($a->class ?? '') === ($b->class ?? ''); }
        if ($a->isArray()) {
            $ae = $a->element;
            $be = $b->element;
            if ($ae === null || $be === null) { return $ae === $be; }
            return $ae->kind === $be->kind;
        }
        return true;
    }

    /** Return functions whose vec-local stores currently use a STRING/CELL key.
     *  These are the only bodies that need another pass in the assoc-key loop. */
    /**
     * @return array<string,bool>
     */
    private function untypedAssocKeyStoreFunctions(Module $module): array
    {
        $out = [];
        foreach ($this->functionsForScope($module) as $fn) {
            if (!$this->bodyHas($fn, 'se:' . Node::KIND_LOAD_LOCAL)) { continue; }
            if ($this->bodyHasUntypedAssocKeyStore($fn->body)) {
                $out[$fn->name] = true;
            }
        }
        return $out;
    }

    private function bodyHasUntypedAssocKeyStore(Node $n): bool
    {
        if ($n->kind === Node::KIND_STORE_ELEMENT) {
            $se = $n;
            if ($se->array->kind === Node::KIND_LOAD_LOCAL
                && $se->array->type->isVec()
                && $se->index->kind !== Node::KIND_NULL_CONST
                && ($se->index->type->kind === Type::KIND_STRING
                    || $se->index->type->kind === Type::KIND_CELL)) {
                return true;
            }
        }
        foreach (Walk::children($n) as $c) {
            if ($this->bodyHasUntypedAssocKeyStore($c)) { return true; }
        }
        return false;
    }

    private function valueReadsLocal(Node $v, string $name): bool
    {
        if ($v->kind === Node::KIND_LOAD_LOCAL && $v->name === $name) {
            return true;
        }
        foreach (Walk::children($v) as $c) {
            if ($this->valueReadsLocal($c, $name)) { return true; }
        }
        return false;
    }

    /** A value expression that SYNTACTICALLY yields a float: a float literal, a
     *  `(float)` cast, a float-returning math builtin, or arithmetic with any of
     *  those as an operand (`$s + 1.5`). Recursion is limited to numeric ops so a
     *  float used only as a call arg / index does not falsely promote the target. */
    private function valueIsFloatProducing(Node $v): bool
    {
        $k = $v->kind;
        if ($k === Node::KIND_FLOAT_CONST) { return true; }
        if ($k === Node::KIND_CAST) { return $v->target === 'float'; }
        if ($k === Node::KIND_CALL) { return $this->isFloatReturningBuiltin($v->function); }
        if ($k === Node::KIND_ADD || $k === Node::KIND_SUB || $k === Node::KIND_MUL
            || $k === Node::KIND_DIV || $k === Node::KIND_NEG) {
            foreach (Walk::children($v) as $c) {
                if ($this->valueIsFloatProducing($c)) { return true; }
            }
        }
        return false;
    }

    private function isFloatReturningBuiltin(string $fn): bool
    {
        $pos = \strrpos($fn, '\\');
        $n = $pos === false ? $fn : \substr($fn, $pos + 1);
        $n = \strtolower($n);
        return $n === 'floatval' || $n === 'sqrt' || $n === 'floor' || $n === 'ceil' || $n === 'peek_f64'
            || $n === 'round' || $n === 'fmod' || $n === 'sin' || $n === 'cos'
            || $n === 'tan' || $n === 'asin' || $n === 'acos' || $n === 'atan'
            || $n === 'atan2' || $n === 'sinh' || $n === 'cosh' || $n === 'tanh'
            || $n === 'log1p' || $n === 'expm1' || $n === 'asinh' || $n === 'acosh' || $n === 'atanh'
            || $n === 'exp' || $n === 'log' || $n === 'log10' || $n === 'hypot'
            || $n === 'pi' || $n === 'deg2rad' || $n === 'rad2deg';
    }

    /**
     * Coarse, pre-inference value class of a stored element value — only for
     * nodes whose kind fixes the type (literals, array/new). int and float stay
     * apart: a raw element word is an i64 or a double, and converting one into
     * the other changes the value php hands back (`$f = [1.5]; $f[0] = 3` keeps
     * int 3); anything unclassifiable
     * (a call / var / property read) returns '' and is ignored. ≥2 distinct
     * classes on one array ⇒ a genuinely mixed array (seed a cell element).
     */
    private function coarseValueClass(Node $v): string
    {
        $k = $v->kind;
        if ($k === Node::KIND_INT_CONST) { return 'int'; }
        if ($k === Node::KIND_FLOAT_CONST) { return 'float'; }
        if ($k === Node::KIND_STRING_CONST || $k === Node::KIND_CONCAT) { return 'string'; }
        if ($k === Node::KIND_BOOL_CONST) { return 'bool'; }
        if ($k === Node::KIND_NULL_CONST) { return 'null'; }
        if ($k === Node::KIND_ARRAY_LIT) { return 'array'; }
        if ($k === Node::KIND_NEW_OBJ) { return 'obj'; }
        return '';
    }

    /** A definitively string-typed element key (no type mutation). */
    private function isStringKey(Node $idx): bool
    {
        $k = $idx->kind;
        if ($k === Node::KIND_STRING_CONST) { return true; }
        if ($k === Node::KIND_CONCAT)       { return true; }
        if ($k === Node::KIND_INT_CONST)    { return false; }
        if ($k === Node::KIND_CAST)         { return $idx->type->kind === Type::KIND_STRING; }
        if ($k === Node::KIND_LOAD_LOCAL) {
            $t = $this->localTypes[$idx->name] ?? null;
            if ($t !== null && $t->kind === Type::KIND_STRING) { return true; }
        }
        // Any other expression whose inferred type resolved to string —
        // a property read (`$decl->name`), method call, ternary, etc.
        // Set only after the first inference pass; the pre-inference
        // scan sees unknown here and falls through (no false positive).
        return $idx->type->kind === Type::KIND_STRING;
    }

    private function arithType(Node $left, Node $right): Type
    {
        $lt = $this->inferNode($left);
        $rt = $this->inferNode($right);
        $hook = $this->operatorHookType($lt, $rt);
        if ($hook !== null) { return $hook; }
        if ($lt->kind === Type::KIND_FLOAT || $rt->kind === Type::KIND_FLOAT) {
            return Type::float_();
        }
        if ($lt->kind === Type::KIND_INT && $rt->kind === Type::KIND_INT) {
            return Type::int_();
        }
        // A NUMERIC cell operand (int|float union) keeps the result a numeric
        // cell so emitArith routes to the runtime promoting tagged-arith. A
        // PLAIN mixed cell is NOT numeric → falls through to unknown (the
        // integer path), which the compiler's own untyped-param arithmetic
        // relies on — broadening to every cell SIGKILLs the self-build.
        if (($lt->isNumericCell() || $rt->isNumericCell())
            && $this->isNumericish($lt) && $this->isNumericish($rt)) {
            return Type::numericCell(Type::arithAtoms($lt, $rt));
        }
        // Inside a CLOSURE body, a plain cell + cell (untyped callback params,
        // e.g. array_reduce's `fn($c, $x) => $c + $x`) is a runtime numeric op:
        // type it numericCell so emitArith routes to tagged-arith, which promotes
        // to float iff either operand is float AT RUNTIME (a raw int add would
        // truncate a float carry). Named-fn untyped-param arithmetic keeps the
        // integer-raw path (the self-build relies on it — see $inClosureBody).
        if ($this->inClosureBody
            && $lt->kind === Type::KIND_CELL && $rt->kind === Type::KIND_CELL) {
            return Type::numericCell();
        }
        // A PLAIN mixed cell in numeric arithmetic. Which of int-or-float PHP
        // does is decided by the TAG, at runtime — exactly what the numeric-cell
        // path above already asks `__manticore_tagged_<op>` to do (and that
        // helper also promotes an int overflow to float, which the raw path
        // silently wraps). The integer path below instead unboxes every cell
        // with unbox_int, so a cell holding 1.5 answered `int(1)` for `$v + 1`.
        //
        // Both operands must be numeric-ish: a string / array / object / erased
        // partner has its own arithmetic path (strtol coercion, array union, …)
        // and must not be dragged into the tagged helpers.
        //
        // Tagged arith is the first consumer that TRUSTS `cell` to mean "the
        // word carries a tag". It was held back while three producers said cell
        // and stored a RAW word (the `$GLOBALS['x']` view, an unhinted static
        // property, the elements of an erased array); each is closed at the
        // producer (docs/design/value-channels.md, P1–P4, 2026-09-20), so the
        // consumer may trust the claim. A string operand is a numeric cell too:
        // the helper decides int-or-float from the string itself.
        // {@see docs/design/unknown-cell-soundness.md §18.3}
        if (($lt->kind === Type::KIND_CELL || $rt->kind === Type::KIND_CELL)
            && $this->cellArithOperand($lt) && $this->cellArithOperand($rt)) {
            return Type::numericCell(Type::arithAtoms($lt, $rt));
        }
        // A numeric STRING operand beside a string / int / cell: php decides
        // int-or-float from the text (`"10" + "5.5"` is float(15.5)), so the result
        // is a numeric cell and the tagged helper reads the strings at run time.
        if ($lt->kind === Type::KIND_STRING && ($rt->kind === Type::KIND_STRING || $this->cellArithOperand($rt))
            || $rt->kind === Type::KIND_STRING && $this->cellArithOperand($lt)) {
            return Type::numericCell(Type::NUM_INT | Type::NUM_FLOAT);
        }
        // Everything left takes the INTEGER path, and that path is total: it
        // coerces every operand to i64 first (strtol for a string, unbox_int
        // for a cell, the raw word otherwise — {@see EmitLlvmExpr::
        // coerceArithOperand}), then emits `add/sub/mul i64`. So the value
        // this node produces IS a plain int, and typing it `unknown` was the
        // type lying about a representation codegen had already chosen.
        //
        // The lie was not free. An erased sum stored into a cell channel went
        // through boxToCell(unknown) → the probing boxer, which dereferences
        // the word at ptr-8 to look for an allocator magic: every result above
        // 65535 looked like a pointer and SIGSEGV'd (`$a[$i] = $a[$i] + $n`
        // over an array_fill counter). Into a `mixed` PROPERTY the same word
        // was stored raw and read back as a denormal double.
        //
        // …but only for operands whose representation is actually known. An
        // ERASED one may be a BOXED word fed raw into `add i64`, and then the
        // result is that cell arithmetic-ed: `box_int(42) + 1` is `box_int(43)`,
        // because the payload lives in the low bits. Claiming `int` there tells
        // echo to print the tagged word (`-4222124650659797`), where `unknown`
        // leaves it to dispatch on the tag and answer 43.
        //
        // Nothing is lost by conceding this: the CELL operands that motivated
        // the honest typing — an array_fill element, a `mixed` property — now
        // take the tagged path above, which is right rather than accidentally
        // right. What is left here is the genuinely erased case, and `unknown`
        // is what it is. {@see docs/design/unknown-cell-soundness.md §18}
        if ($lt->kind === Type::KIND_UNKNOWN || $rt->kind === Type::KIND_UNKNOWN) {
            return Type::unknown();
        }
        // Typing it `int` changes no emitted arithmetic — only what consumers
        // believe, so they box it with box_int instead of guessing.
        return Type::int_();
    }

    /** A statement/block that always exits its enclosing flow (return/throw). */
    /** Every path through $n ends in return/throw (conservative: false when unsure). */
    private function alwaysExits(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_RETURN || $k === Node::KIND_THROW) { return true; }
        if ($k === Node::KIND_BLOCK) {
            foreach ($n->stmts as $s) {
                if ($this->alwaysExits($s)) { return true; }
            }
            return false;
        }
        if ($k === Node::KIND_IF) {
            return $n->else !== null && $this->alwaysExits($n->then) && $this->alwaysExits($n->else);
        }
        return false;
    }

    private function blockDiverges(Node $n): bool
    {
        $k = $n->kind;
        if ($k === Node::KIND_RETURN || $k === Node::KIND_THROW) { return true; }
        if ($k === Node::KIND_BLOCK) {
            $stmts = $n->stmts;
            $c = \count($stmts);
            if ($c === 0) { return false; }
            return $this->blockDiverges($stmts[$c - 1]);
        }
        return false;
    }

    /**
     * Flow-sensitive cell promotion at an if/else merge. A local bound to
     * DISTINCT scalar kinds on the two paths (`if ($b) $x = 1.5; else $x = "hi";`)
     * can't ride the single i64 slot raw past the merge. Append a self-boxing
     * `$x = box($x)` at the END of each path so the slot holds a NaN-boxed cell
     * after the if; mark the name so mergeLocals types post-merge reads cell.
     * Reads BEFORE/INSIDE the branches stay concrete (the box is last), and a
     * later concrete re-assignment re-narrows the slot — so the original name
     * keeps its reps everywhere else (no whole-name promotion). An array KEY is
     * no exception: a cell key dispatches by tag on read, store, isset and
     * unset, and exempting one left the merge typed `unknown` — a raw int on
     * one path and a boxed word on the other, fed raw into `add i64`.
     * Scalar-only: a string used raw stays raw on its own paths.
     * @param array<string,Type> $thenLocals @param array<string,Type> $otherLocals
     */
    private function planMergeShadow(If_ $node, array $thenLocals, array $otherLocals): void
    {
        foreach ($thenLocals as $name => $tT) {
            if (!isset($otherLocals[$name])) { continue; }
            $oT = $otherLocals[$name];
            // Any two DIFFERENT kinds a cell carries (a scalar, a string, an
            // array, an object) share no raw word: their union types UNKNOWN,
            // and every consumer reads whichever repr the static type guessed —
            // `$t = []; if (is_array($r)) { $t = $r; }` over a `mixed $r` faulted
            // in the next foreach; `'abc'` vs `[1,2]` printed a pointer. Box both
            // arms so the slot is uniformly tagged. Two arms of one kind (two
            // arrays, two objects) agree on the raw repr and stay raw.
            if (!$this->joinDisagrees($tT, $oT) || $this->sharedWordErased($name, $tT, $oT)) { continue; }
            if (isset($this->refPinnedLocals[$name])) { continue; }
            // A static / global-backed slot has ONE repr, its decl's (the join of
            // every store, {@see InferNodes::inferStaticLocalDecl}); a box-back
            // planted here would retype the local cell against a string slot.
            if (isset($this->globalBackedNames[$name])
                || ($this->inMainBody && isset($this->mainGlobalNames[$name]))) { continue; }
            $this->cellMergeLocals[$name] = true;
            // Idempotent across the re-runs of this pass: the arm's FLOW type
            // after `$f = 1.5` is still float on the next run, so without this
            // every run appended one more `$f = $f` per arm (four per arm at
            // the fixpoint, each an own_alias + drop + store in the binary).
            $this->plantBoxBack($node->then, $name, $tT);
            if ($node->else === null) {
                $node->else = new Block([$this->boxBackStore($name, $oT)], Type::void());
            } else {
                $this->plantBoxBack($node->else, $name, $oT);
            }
        }
    }

    /**
     * One arm's locals as an if/else merge must compare them: a guard narrows a
     * local (`$x instanceof C` → `obj<C>`) without touching its slot, so a local
     * no store reached since keeps the representation it was narrowed from —
     * the one the other arm must agree with. A name both arms still hold
     * narrowed is one slot read alike on both, and keeps its read type.
     *
     * Read off the narrowed type alone, `if ($l instanceof M) { $l = new M(); }`
     * took the raw object the arm STORED for the cell it entered with, and no
     * box-back was planted: the loop head met a raw object and a cell (#338).
     * @param array<string,Type> $locals @param array<string,Type> $ns @param array<string,Type> $otherNs
     * @return array<string,Type>
     */
    private function slotView(array $locals, array $ns, array $otherNs): array
    {
        $out = [];
        foreach ($locals as $name => $t) {
            $slot = $t;
            if (isset($ns[$name]) && !isset($otherNs[$name]) && $t->kind === Type::KIND_OBJ) {
                $slot = $ns[$name];
            }
            $out[$name] = $slot;
        }
        return $out;
    }

    /** The narrowings both arms still hold past their merge.
     *  @param array<string,Type> $a @param array<string,Type> $b
     *  @return array<string,Type> */
    private static function commonNarrowSlots(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $name => $t) {
            if (isset($b[$name]) && $b[$name]->exactString() === $t->exactString()) { $out[$name] = $t; }
        }
        return $out;
    }

    /**
     * The inverse of {@see planMergeShadow}, for a promotion a LATER run no
     * longer needs. The plant is sticky (`declaredType`), but the arm types it
     * was planted on are not: `$t = tables(); $lh = $t[0];` beside `$lh =
     * build();` disagreed while `tables()` still returned the `null|array`
     * static as a cell, and agreed (`vec[vec[int]]` both) once NarrowReturns
     * and Monomorphize made them concrete. The box-backs then stayed, so every
     * pass through the merge rebuilt the array as a fresh cell array (a copy of
     * every element) and boxed it into a slot whose raw predecessor nothing
     * released — the whole Huffman table, per inflate call. Two arms of one kind
     * agree on the raw word, which is exactly the case planMergeShadow skips, so
     * take the pair back out and let the slot stay raw.
     *
     * Only a PAIR — one box-back of the name ending each arm — is taken back:
     * that is the shape planMergeShadow plants and nothing else does. The caller
     * leaves a diverging if/else alone, and types each name answered here with
     * the union of its two arms: the slot leaves both raw.
     *
     * @param array<string,Type> $thenSlots {@see unnarrowedSlots}
     * @return array<string,Type> name => its merged type past the if/else
     */
    private function unplantAgreedBoxBacks(Block $then, Block $else, array $thenSlots): array
    {
        $out = [];
        $names = self::trailingBoxBackNames($then);
        foreach ($names as $name) {
            $ti = self::boxBackIndex($then, $name);
            $ei = self::boxBackIndex($else, $name);
            if ($ti < 0 || $ei < 0) { continue; }
            // A box-back before a loop-leaving jump serves the LOOP (the slot a
            // re-kinded loop variable exits in), not this if/else pair.
            if (isset($this->loopExitNames[$name])
                && (self::boxBackEnd($then) !== \count($then->stmts)
                    || self::boxBackEnd($else) !== \count($else->stmts))) { continue; }
            $tT = self::boxBackValueType($then->stmts[$ti]);
            $oT = self::boxBackValueType($else->stmts[$ei]);
            if ($tT->kind !== $oT->kind || $this->joinDisagrees($tT, $oT)) { continue; }
            // The box-back reads the arm's NARROWED type; the slot it boxes holds
            // the representation the arm entered with.
            if (isset($thenSlots[$name]) && $this->joinDisagrees($thenSlots[$name], $oT)) { continue; }
            $then->stmts = self::withoutStmt($then->stmts, $ti);
            $else->stmts = self::withoutStmt($else->stmts, $ei);
            $out[$name] = $this->unionTypes($tT, $oT);
        }
        return $out;
    }

    /** The names of the box-back run ending `$block` ({@see boxBackEnd}).
     *  @return string[] */
    private static function trailingBoxBackNames(Block $block): array
    {
        $out = [];
        for ($i = self::boxBackEnd($block) - 1; $i >= 0; $i--) {
            $name = self::selfStoreName($block->stmts[$i]);
            if ($name === '') { break; }
            $out[] = $name;
        }
        return $out;
    }

    /** Index of `$name`'s box-back in the run ending `$block`, -1 when none —
     *  the lookup {@see endsWithBoxBack} answers yes/no for. A box-back is a
     *  store typed cell over a non-cell read of its own name. */
    private static function boxBackIndex(Block $block, string $name): int
    {
        for ($i = self::boxBackEnd($block) - 1; $i >= 0; $i--) {
            $st = $block->stmts[$i];
            $sn = self::selfStoreName($st);
            if ($sn === '') { return -1; }
            if ($sn !== $name) { continue; }
            if ($st->type->kind !== Type::KIND_CELL) { return -1; }
            $vt = self::boxBackValueType($st);
            if ($vt->kind === Type::KIND_CELL || $vt->kind === Type::KIND_UNKNOWN) { return -1; }
            return $i;
        }
        return -1;
    }

    /**
     * Drop every planted box-back that boxes nothing: a `$x = $x` stored cell over
     * a read of `$x` that is itself cell. A plant is sticky (`declaredType`), so a
     * merge that disagreed only in some intermediate run of the fixpoint leaves
     * one behind after the local settled on cell; how many such leftovers a body
     * carries then depends on the path to the fixpoint, not on the fixpoint.
     * Run once, after the last inference.
     */
    public static function dropSettledBoxBacks(Module $module): void
    {
        foreach ($module->functions as $fn) {
            // A parameter ARRIVES in its declared representation: its box-back boxes that word, whatever the local settled on.
            /** @var array<string, bool> $raw */
            $raw = [];
            foreach ($fn->params as $p) {
                if ($p->type->kind !== Type::KIND_CELL) { $raw[$p->name] = true; }
            }
            self::dropSettledIn($fn->body, $raw);
        }
    }

    /** @param array<string, bool> $raw */
    private static function dropSettledIn(Node $n, array $raw): void
    {
        if ($n instanceof Block) { $n->stmts = self::withoutSettled($n->stmts, $raw); }
        if ($n instanceof Switch_) {
            foreach ($n->arms as $arm) { $arm->body = self::withoutSettled($arm->body, $raw); }
        }
        if ($n instanceof TryCatch_) {
            $n->tryBody = self::withoutSettled($n->tryBody, $raw);
            foreach ($n->catches as $c) { $c->body = self::withoutSettled($c->body, $raw); }
            $n->finallyBody = self::withoutSettled($n->finallyBody, $raw);
        }
        foreach (Walk::children($n) as $c) { self::dropSettledIn($c, $raw); }
    }

    /** @param Node[] $stmts
     *  @param array<string, bool> $raw
     *  @return Node[] */
    private static function withoutSettled(array $stmts, array $raw): array
    {
        $out = [];
        $dropped = false;
        foreach ($stmts as $st) {
            if ($st instanceof StoreLocal && $st->declaredType !== null
                && $st->declaredType->kind === Type::KIND_CELL
                && $st->type->kind === Type::KIND_CELL
                && self::selfStoreName($st) !== '' && !isset($raw[$st->name])
                && $st->value->type->kind === Type::KIND_CELL) {
                $dropped = true;
                continue;
            }
            $out[] = $st;
        }
        return $dropped ? $out : $stmts;
    }

    /** The name of a `$x = $x` self-store, '' for any other statement. */
    private static function selfStoreName(Node $st): string
    {
        if (!($st instanceof StoreLocal)) { return ''; }
        $v = $st->value;
        if (!($v instanceof LoadLocal)) { return ''; }
        return $v->name === $st->name ? $st->name : '';
    }

    /** The concrete type a box-back boxes — narrowed first: a field of a
     *  subclass read through a base `Node` faults natively. */
    private static function boxBackValueType(Node $st): Type
    {
        if (!($st instanceof StoreLocal)) { return Type::unknown(); }
        $v = $st->value;
        if (!($v instanceof LoadLocal)) { return Type::unknown(); }
        return $v->type;
    }

    /** @param Node[] $stmts
     *  @return Node[] */
    private static function withoutStmt(array $stmts, int $at): array
    {
        $out = [];
        $n = \count($stmts);
        for ($i = 0; $i < $n; $i++) {
            if ($i !== $at) { $out[] = $stmts[$i]; }
        }
        return $out;
    }

    /** `$name = box($name)`: a StoreLocal typed cell whose value is the concrete
     *  read of $name — the (store cell + value concrete) combo EmitLlvm boxes.
     *  `$slot` overrides the destination type: a float slot coerces the same way
     *  (store float + int value → sitofp), which is what a loop-widened numeric
     *  PARAM needs at entry. */
    private function boxBackStore(string $name, Type $concrete, ?Type $slot = null): StoreLocal
    {
        $dest = $slot ?? Type::cell();
        $st = new StoreLocal($name, new LoadLocal($name, $concrete), $dest);
        // The store's type IS the slot repr, and it must survive every later
        // re-inference: `declaredType` is the one field inferStoreLocal treats
        // as authoritative. Without it the next run retyped the planted store
        // to the arm's concrete flow type (int / string), the emitter stored
        // RAW into the cell slot, and only the fresh box-back each run
        // appended behind it kept the slot boxed by accident.
        $st->declaredType = $dest;
        return $st;
    }

    /** Does a foreach binding `$name` leave its loop in a cell slot — a name a
     *  loop re-kinds, or one that enters this loop a cell? */
    private function bindingExitsCell(string $name): bool
    {
        if (isset($this->cellLoopLocals[$name])) { return true; }
        $t = $this->localTypes[$name] ?? null;
        return $t !== null && $t->kind === Type::KIND_CELL;
    }

    /** How many reads of local `$name` sit under `$n` outside every foreach
     *  that binds it (whose body reads its own binding). */
    private static function readsOutsideBinders(Node $n, string $name): int
    {
        if ($n instanceof Foreach_ && ($n->valueVar === $name || $n->keyVar === $name)) {
            return self::readsOutsideBinders($n->array, $name);
        }
        $c = ($n instanceof LoadLocal && $n->name === $name) ? 1 : 0;
        foreach (Walk::children($n) as $ch) { $c = $c + self::readsOutsideBinders($ch, $name); }
        return $c;
    }

    /**
     * The box-back of `$name` before every `break` / `continue` under `$n` that
     * leaves the loop whose body `$n` is: `$depth` loops / switches in between,
     * so such a jump's level is `$depth + 1`. Idempotent across re-inference.
     */
    private function boxBackBeforeJumps(Node $n, string $name, Type $concrete, int $depth): void
    {
        if ($n instanceof Block) {
            $out = [];
            $changed = false;
            foreach ($n->stmts as $i => $s) {
                if (($s instanceof Break_ || $s instanceof Continue_) && $s->level === $depth + 1) {
                    $prev = $i > 0 ? $n->stmts[$i - 1] : null;
                    if (!($prev instanceof StoreLocal && $prev->name === $name && $prev->value instanceof LoadLocal
                        && $prev->value->name === $name)) {
                        $out[] = $this->boxBackStore($name, $concrete);
                        $changed = true;
                    }
                }
                $out[] = $s;
            }
            if ($changed) { $n->stmts = $out; }
        }
        $inner = $n instanceof While_ || $n instanceof For_ || $n instanceof DoWhile_
            || $n instanceof Foreach_ || $n instanceof Switch_;
        if ($n instanceof Switch_) {
            foreach ($n->arms as $arm) {
                $b = new Block($arm->body, Type::void());
                $this->boxBackBeforeJumps($b, $name, $concrete, $depth + 1);
                $arm->body = $b->stmts;
            }
            return;
        }
        if ($n instanceof TryCatch_) {
            $b = new Block($n->tryBody, Type::void());
            $this->boxBackBeforeJumps($b, $name, $concrete, $depth);
            $n->tryBody = $b->stmts;
            foreach ($n->catches as $c) {
                $cb = new Block($c->body, Type::void());
                $this->boxBackBeforeJumps($cb, $name, $concrete, $depth);
                $c->body = $cb->stmts;
            }
            return;
        }
        foreach (Walk::children($n) as $c) {
            $this->boxBackBeforeJumps($c, $name, $concrete, $inner ? $depth + 1 : $depth);
        }
    }

    /** An element kind a binding boxes by TAG alone — no rebuild, no ordinal:
     *  a scalar, a string, a plain object.
     *  @param array<string, \Compile\Mir\EnumDef> $enums */
    private static function bindBoxesByTag(Type $t, array $enums): bool
    {
        $k = $t->kind;
        if ($k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL
            || $k === Type::KIND_STRING) { return true; }
        if ($k !== Type::KIND_OBJ) { return false; }
        $c = $t->class ?? '';
        return $c !== '' && !isset($enums[$c]) && $c !== 'Closure' && !\str_starts_with($c, '__closure_');
    }

    /** Append the box-back to an arm — BEFORE a trailing `break`/`continue`:
     *  behind the jump it is dead code, and the slot leaves the arm raw to the
     *  loop header or exit that reads it as the cell this merge promised. */
    private function plantBoxBack(Block $arm, string $name, Type $concrete): void
    {
        $end = self::boxBackEnd($arm);
        if (self::endsWithBoxBack($arm, $name, $end)) { return; }
        $st = $this->boxBackStore($name, $concrete);
        $c = \count($arm->stmts);
        if ($end === $c) {
            $arm->stmts[] = $st;
            return;
        }
        $jump = $arm->stmts[$c - 1];
        $arm->stmts[$c - 1] = $st;
        $arm->stmts[] = $jump;
    }

    /** Where an arm's box-backs end: before its trailing break/continue. */
    private static function boxBackEnd(Block $arm): int
    {
        $c = \count($arm->stmts);
        if ($c === 0) { return 0; }
        $k = $arm->stmts[$c - 1]->kind;
        return $k === Node::KIND_BREAK || $k === Node::KIND_CONTINUE ? $c - 1 : $c;
    }

    /** Does `$block` already end in the `$name = $name` box-back store
     *  {@see boxBackStore} appends? Any trailing run of box-backs for other
     *  names is looked through, so the order they were appended in does not
     *  matter. `$end` = one past the last box-back slot ({@see boxBackEnd}). */
    private static function endsWithBoxBack(Block $block, string $name, int $end): bool
    {
        for ($i = $end - 1; $i >= 0; $i--) {
            $st = $block->stmts[$i];
            if (!($st instanceof StoreLocal) || !($st->value instanceof LoadLocal)
                || $st->value->name !== $st->name) {
                return false;
            }
            if ($st->name === $name) { return true; }
        }
        return false;
    }

    /** A scalar value kind (or an already-boxed cell) — boxable into a slot. */
    private function isScalarOrCell(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_STRING || $k === Type::KIND_BOOL
            || $k === Type::KIND_CELL;
    }

    /** Kinds a `null` merge arm may box INTO a shared cell slot: only the
     *  NON-pointer scalars (int/float/bool), plus an already-tagged cell. Their
     *  null cannot ride the slot raw — `0`/`0.0`/`false` collide with a real
     *  value — so `$x = null; if ($c) $x = 5;` must become a tagged cell (the null
     *  side via `box_null`) for `=== null` and reads to stay correct.
     *  STRING/ARRAY/OBJ/CLOSURE are EXCLUDED: those are pointer kinds whose null
     *  IS ptr 0. `null|obj` is already kept as `obj` by {@see \Compile\Mir\Type::
     *  unionWith}; `null|string` staying a raw nullable string is the RIGHT model
     *  but a `null∪string ⇒ string` unionWith rule UNMASKS latent
     *  "declared `string[]` holds a tagged cell" arrays (a self-host `array_retain_
     *  str` crash on generic traits) — that is the `unknown→cell` string sub-epic,
     *  deferred here. See memory `repr-consistency-null-scalar-erasure`. */
    private function nullBoxesWith(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_BOOL || $k === Type::KIND_CELL;
    }

    /** A type whose null rides the slot RAW as ptr 0 ({@see LowerTypes::
     *  lowerTypeHint}'s nullable-POINTER note), so a `null`-seeded slot can take
     *  it and still answer `=== null` at runtime instead of folding statically.
     *
     *  INT/FLOAT/BOOL are excluded deliberately: their null is NOT ptr 0 — it
     *  would collide with `0`/`0.0`/`false` — so a numeric accumulator needs the
     *  tagged-cell promotion below, not this. UNKNOWN is included because it is
     *  the erased-pointer case this fires on in practice: the body's own
     *  `$acc->m()` types unknown precisely BECAUSE the entry says null, so
     *  keying on a concrete body type would never converge. */
    private function isPointerKind(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_OBJ || $k === Type::KIND_UNION
            || $k === Type::KIND_UNKNOWN || $k === Type::KIND_ARRAY
            || $k === Type::KIND_STRING || $k === Type::KIND_CLOSURE;
    }

    /** {@see isPointerKind} less UNKNOWN: a merge must not claim an erased word is a pointer. */
    private function isConcretePointerKind(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_OBJ || $k === Type::KIND_ARRAY || $k === Type::KIND_STRING
            || $k === Type::KIND_CLOSURE;
    }

    private function markArithLocal(?Node $operand): void
    {
        if ($operand !== null && $operand->kind === Node::KIND_LOAD_LOCAL) {
            $this->arithUsedLocals[$operand->name] = true;
        }
    }

    /** The name behind a by-ref ARGUMENT — a plain lvalue, or the `RefAddr_` the
     *  lowering wraps one in — pinned to the callee's declared representation. */
    private function markRefPinnedLocal(Node $arg): void
    {
        if ($arg->kind === Node::KIND_LOAD_LOCAL) {
            $this->refPinnedLocals[$arg->name] = true;
            return;
        }
        if ($arg->kind === Node::KIND_REF_ADDR && $arg->target !== '') {
            $this->refPinnedLocals[$arg->target] = true;
        }
    }

    /** A type whose slot is a RAW scalar, so a by-ref callee writing it back
     *  fixes the caller's representation too. */
    private function isScalarReprKind(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_BOOL || $k === Type::KIND_STRING;
    }

    /** The literal `true` (the `||` short-circuit then arm). */
    private function isLiteralTrue(?Node $n): bool
    {
        if ($n !== null && $n->kind === Node::KIND_BOOL_CONST) {
            return $n->value === true;
        }
        return false;
    }

    /** The literal `false` (the `&&` short-circuit else arm). */
    private function isLiteralFalse(Node $n): bool
    {
        if ($n->kind === Node::KIND_BOOL_CONST) {
            return $n->value === false;
        }
        return false;
    }

    /** Unwrap the `!!B` truthiness wrapper (`Not_(Not_(B))`) → B, or null. */
    private function unwrapNotNot(Node $n): ?Node
    {
        if ($n->kind === Node::KIND_NOT) {
            $inner = $n->operand;
            if ($inner->kind === Node::KIND_NOT) {
                return $inner->operand;
            }
        }
        return null;
    }

    /** Name of the param at index `$i` (counted walk — T5-safe). */
    private function paramNameAt(FunctionDef $cf, int $i): string
    {
        $j = 0;
        foreach ($cf->params as $p) {
            if ($j === $i) { return $p->name; }
            $j = $j + 1;
        }
        return '';
    }

    /** A concrete value-carrying kind (boxable into a cell). */
    private function isValueKind(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_STRING || $k === Type::KIND_BOOL
            || $k === Type::KIND_ARRAY || $k === Type::KIND_OBJ;
    }

    /** `new A | new B` beside a string / scalar arm (a `match` of `DefaultExpression|string`): carried by a cell's tag. */
    private function objUnionBesideValue(Type $a, Type $b): bool
    {
        return ($this->isObjectUnion($a) && $this->isValueKind($b)) || ($this->isValueKind($a) && $this->isObjectUnion($b));
    }

    /** int / float / an already-numeric cell — a numeric arithmetic arm. */
    private function isNumericish(Type $t): bool
    {
        return $t->kind === Type::KIND_INT || $t->kind === Type::KIND_FLOAT
            || $t->isNumericCell();
    }

    /** An operand the TAGGED arithmetic helpers can take: a concrete number, or
     *  any cell (they dispatch on its tag). Deliberately NOT a string/array/obj
     *  or an erased word — each of those has its own arithmetic path. */
    private function cellArithOperand(Type $t): bool
    {
        return $t->kind === Type::KIND_INT || $t->kind === Type::KIND_FLOAT
            || $t->kind === Type::KIND_CELL;
    }


    /** Cell type for a value union of two arms: a NUMERIC cell (int|float) when
     *  both arms are numeric so arithmetic can promote at runtime, else a plain
     *  mixed cell. Same NaN-boxed repr either way (every cell consumer matches
     *  on KIND_CELL); the numeric flag only gates the cell-arith path. */
    private function unifyToCell(Type $a, Type $b): Type
    {
        if ($this->isNumericish($a) && $this->isNumericish($b)) {
            return Type::numericCell(Type::numericAtomsOf($a) | Type::numericAtomsOf($b));
        }
        return Type::cell();
    }

    /** Pair a concrete branch type with a NULL sibling: a tagged cell so null is
     *  representable and renders as NULL. A numeric scalar → numeric cell (arith
     *  still promotes); a string/object/ARRAY → a plain cell. null / unknown /
     *  an already-cell type are returned unchanged.
     *
     *  An ARRAY arm lifts to a cell here (a TERNARY / local context) so
     *  `is_null`/`gettype`/`=== null` dispatch on the runtime tag — a raw vec
     *  has no null representation a static consumer would test (`ternary_null_
     *  arm_objarray` asserts exactly this). This is the OPPOSITE of a `?array`
     *  RETURN, which stays raw ({@see InferNodes::inferReturn}): a return flows
     *  to callers reading a bare-`array` param raw, and cellifying it faults
     *  (`fccParamsAndArgs`). The two are genuinely different consumers. */
    private function nullableOf(Type $t): Type
    {
        $k = $t->kind;
        if ($k === Type::KIND_INT || $k === Type::KIND_FLOAT || $k === Type::KIND_BOOL) {
            return Type::numericCell(Type::numericAtomsOf($t) | Type::NUM_NULL);
        }
        if ($k === Type::KIND_STRING || $k === Type::KIND_OBJ || $k === Type::KIND_ARRAY) {
            return Type::cell();
        }
        return $t;
    }

    /** A plain-ternary null arm whose SIBLING is a scalar (int/float/string/
     *  bool) or an ARRAY must lift to a nullable cell so null renders as NULL
     *  (not the sibling's zero: `$c ? 5 : null` else int(0); `$c ? [1] : null`
     *  else array(0); is_null/gettype mistold). A cell dispatches on the runtime
     *  tag, so those consumers read null correctly for free.
     *
     *  OBJECT siblings are deliberately NOT lifted: a null object is already a
     *  0 pointer (var_dump/`===`/instanceof read it right), and boxing to a cell
     *  loses the static class the inline `clone` lowering needs (the descriptor
     *  header carries no size/prop layout for a generic runtime clone). The
     *  remaining obj-null gaps (is_null/gettype short-circuiting on the static
     *  obj type) are fixed at those builtins instead. */
    private function scalarNullArm(Type $t): bool
    {
        $k = $t->kind;
        return $k === Type::KIND_INT || $k === Type::KIND_FLOAT
            || $k === Type::KIND_STRING || $k === Type::KIND_BOOL
            || $k === Type::KIND_ARRAY;
    }

    /**
     * True only when a loop-carried local was numerically widened int → float
     * across the body — the ONE case that needs a body re-inference (so the
     * accumulator's in-body LOADS adopt the float type). Restricted to this
     * promotion on purpose: re-inferring for any type change (e.g. an array
     * accumulator's element refining) perturbs the closure/cell paths in
     * prelude helpers (array_map) for no benefit.
     *
     * @param array<string, Type> $a
     * @param array<string, Type> $b
     */
    private function localTypesWidened(array $a, array $b): bool
    {
        foreach ($a as $name => $type) {
            if ($type->kind !== Type::KIND_INT) { continue; }
            if (isset($b[$name]) && $b[$name]->kind === Type::KIND_FLOAT) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, Type> $saved
     * @param array<string, Type> $body
     * @return array<string, Type>
     */
    private function loopMerge(array $saved, array $body): array
    {
        $out = $this->mergeLocals($saved, $body);
        foreach ($saved as $name => $st) {
            if (!isset($body[$name])) { continue; }
            $bt = $body[$name];
            $w = $this->widenNumeric($st, $bt);
            if ($w !== null) {
                $out[$name] = $w;
                // int slot, float body: the merged type is float, but the PRE-LOOP
                // `$f = 1` store already emitted a raw i64 — a float read then
                // bitcasts it to a denormal. Record the name so the re-infer types
                // the whole slot float and that store rides a sitofp.
                if ($w->kind === Type::KIND_FLOAT && $st->kind === Type::KIND_INT
                    && !isset($this->floatLoopLocals[$name])
                    && !isset($this->assocLocals[$name])) {
                    $this->floatLoopLocals[$name] = true;
                    $this->loopPromoGrew = true;
                }
                continue;
            }
            // An ARRAY the loop body proves the ELEMENT of. `$out = []` types its
            // element unknown, and the loop's own `$out[$n] = <string>` is the only
            // evidence there is — but both sides are KIND_ARRAY, so the kind test
            // below sees no change, the entry element stands, and an index READ in
            // that same loop decodes the erased channel as a raw pointer. Pin the
            // name to the merged array type from entry and re-infer, the way a
            // re-kinded scalar is pinned as a cell.
            //
            // Only for an array this function BUILT from `[]` ({@see
            // localBuiltArrays}). An array that arrived from a bare-`array` callee
            // is erased for a reason — its elements may be NaN-boxed cells — and
            // claiming they are strings would read a tag as a pointer.
            if ($st->isArray() && $bt->isArray()
                && isset($this->localBuiltArrays[$name])
                && $this->arrayElemUnknown($st) && !$this->arrayElemUnknown($bt)) {
                $out[$name] = $bt;
                if (!isset($this->elemLoopLocals[$name])) {
                    $this->elemLoopLocals[$name] = $bt;
                    $this->loopPromoGrew = true;
                }
                continue;
            }
            // A `null` seed the body still assigns an ERASED value once the
            // re-run typed the slot from it: nothing made the body concrete, so
            // the value is erased for real, and its null is no raw 0 — an erased
            // 0 is an int 0 ({@see joinDisagrees}). The name is a cell.
            if ($bt->kind === Type::KIND_UNKNOWN && isset($this->nullLoopLocals[$name])
                && $this->nullLoopLocals[$name]->kind === Type::KIND_UNKNOWN
                && !isset($this->refPinnedLocals[$name]) && !isset($this->sharedWordLocals[$name])) {
                unset($this->nullLoopLocals[$name]);
                $out[$name] = Type::cell();
                $this->cellLoopLocals[$name] = true;
                $this->loopPromoGrew = true;
                continue;
            }
            // A NON-numeric kind change across the back-edge (`$x = 0;` then
            // `$x = getenv(…)` in the body) has no raw i64 repr that both sides
            // agree on: unionWith collapses it to `unknown`, which reads back as
            // a raw bit pattern (a float printed as its bits, a string as its
            // pointer). Promote the NAME to a cell — it carries its own tag —
            // and re-run the function so EVERY store to it boxes.
            // Two DIFFERENT closure literals meeting at the back-edge (`$g = fn () => $g();` in
            // a loop): the name holds a callable of unknown shape, not either literal's class.
            if (Type::isClosureLike($st) && Type::isClosureLike($bt)
                && $st->kind === Type::KIND_OBJ && $bt->kind === Type::KIND_OBJ
                && ($st->class ?? '') !== ($bt->class ?? '')) {
                $out[$name] = Type::closure();
                if (!isset($this->nullLoopLocals[$name])) {
                    $this->nullLoopLocals[$name] = Type::closure();
                    $this->loopPromoGrew = true;
                }
                continue;
            }
            // An int (or float) entry the body turns into int|float (`$s = 0;` then `$s += $i / $k`): a numeric cell
            // that says so — int|float, not a plain cell — so its operators and the backends' unboxed pair see it.
            if ($st->kind !== $bt->kind && $st->isNumPure() && $bt->isNumPure()
                && (Type::numericAtomsOf($st) | Type::numericAtomsOf($bt)) === (Type::NUM_INT | Type::NUM_FLOAT)
                && !isset($this->refPinnedLocals[$name])) {
                $out[$name] = Type::numericCell(Type::NUM_INT | Type::NUM_FLOAT);
                if (!isset($this->cellLoopLocals[$name])) {
                    $this->cellLoopLocals[$name] = true;
                    $this->numLoopLocals[$name] = true;
                    $this->loopPromoGrew = true;
                }
                continue;
            }
            if ($st->kind === $bt->kind) { continue; }
            // A `null` slot the body assigns a POINTER: keep the body's type for
            // the whole function ({@see $nullLoopLocals}). Must precede the
            // scalar gate below — an obj/array/string body type is not a scalar,
            // so it would `continue` and leave the body reading the entry NULL.
            // …EXCEPT an UNKNOWN body on a name used in ARITHMETIC: `unknown + int`
            // is unknown, so a numeric accumulator reaches here looking exactly like
            // an object one. Raw ptr 0 cannot represent its null (indistinguishable
            // from a real `0` — an empty loop returned `int(0)`, php says NULL), so
            // let it fall through to the tagged-cell promotion below.
            $arithUnknown = $bt->kind === Type::KIND_UNKNOWN
                && isset($this->arithUsedLocals[$name]);
            if ($st->kind === Type::KIND_NULL && $this->isPointerKind($bt) && !$arithUnknown) {
                $out[$name] = $bt;
                if (!isset($this->nullLoopLocals[$name])) {
                    $this->nullLoopLocals[$name] = $bt;
                    $this->loopPromoGrew = true;
                }
                continue;
            }
            // A `null` slot the body assigns a NON-pointer scalar (int/float/bool):
            // its null cannot ride raw (0/0.0/false collide), and the scalar gate
            // below rejects the null entry — leaving the body to read the stale
            // KIND_NULL and fold `=== null` to a constant. Promote to a cell (the
            // numeric analogue of the pointer case above, and of the merge shadow's
            // {@see nullBoxesWith}); the `cellLoopLocals` store pin boxes the
            // `$x = null;` seed via `box_null`. A numeric body types directly, so
            // no entry/body chicken-and-egg — key on the body kind here.
            if ($st->kind === Type::KIND_NULL && ($this->nullBoxesWith($bt) || $arithUnknown)) {
                if (isset($this->refPinnedLocals[$name])) { continue; }
                $out[$name] = Type::cell();
                if (!isset($this->cellLoopLocals[$name])) {
                    $this->cellLoopLocals[$name] = true;
                    $this->loopPromoGrew = true;
                }
                continue;
            }
            // Any other pair with no raw word in common ({@see joinDisagrees}):
            // an array entry the body leaves a cell (the if/else box-back inside
            // the body produces exactly that), a string the body turns into an
            // array, an object into an int.
            if (!$this->joinDisagrees($st, $bt) || $this->sharedWordErased($name, $st, $bt)) { continue; }
            if (isset($this->refPinnedLocals[$name])) { continue; }
            $out[$name] = Type::cell();
            if (!isset($this->cellLoopLocals[$name])) {
                $this->cellLoopLocals[$name] = true;
                $this->loopPromoGrew = true;
            }
        }
        return $out;
    }

    /**
     * Where two control-flow paths meet with no if/else to plant a box-back on
     * (a `switch` arm entered by a jump or by fall-through, the arms leaving
     * it, a `catch` entered from anywhere in its `try`, the paths out of a
     * `try`/`catch`): a name the paths hold in representations that share no
     * raw word is pinned a cell for the whole function — the {@see loopMerge}
     * discipline, so every store boxes and every read dispatches by tag.
     *
     * @param array<string, Type> $a
     * @param array<string, Type> $b
     * @return array<string, Type>
     */
    private function joinLocals(array $a, array $b): array
    {
        $out = $this->mergeLocals($a, $b);
        foreach ($a as $name => $at) {
            if (!isset($b[$name])) { continue; }
            if ($this->pinDisagreeing($name, $at, $b[$name])) { $out[$name] = Type::cell(); }
        }
        return $out;
    }

    /**
     * Where the alternative paths of an EXPRESSION meet — a ternary's arms
     * (`&&`, `||`, `and`, `or` and `?:` lower to one), `??`'s fallback against
     * the path that skips it — the {@see joinLocals} discipline: an arm has no
     * statement tail to plant a box-back on, so a name an arm REBINDS to a
     * representation the other path does not share is a cell for the whole
     * function. A guard's narrowing is not a rebind: a name whose kind leaves
     * the arm as it entered it holds the value it held before the arms.
     *
     * @param array<string, Type> $pre  the map before either arm, un-narrowed
     * @param array<string, Type> $aIn
     * @param array<string, Type> $aOut
     * @param array<string, Type> $bIn
     * @param array<string, Type> $bOut
     * @return array<string, Type>
     */
    private function joinArmLocals(array $pre, array $aIn, array $aOut, array $bIn, array $bOut): array
    {
        $out = $this->mergeLocals($aOut, $bOut);
        foreach ($aOut as $name => $at) {
            if (!isset($bOut[$name])) { continue; }
            $bt = $bOut[$name];
            if ($at->kind === $bt->kind && ($at->kind !== Type::KIND_OBJ || $at->class === $bt->class)) { continue; }
            $ea = $this->armBinding($name, $pre, $aIn, $at);
            $eb = $this->armBinding($name, $pre, $bIn, $bt);
            if (isset($pre[$name]) && $ea === $pre[$name] && $eb === $pre[$name]) {
                // neither arm stored it, a guard only narrowed its reads: past the join it is what it entered as
                $out[$name] = $pre[$name];
                continue;
            }
            if ($this->pinDisagreeing($name, $ea, $eb)) { $out[$name] = Type::cell(); }
        }
        return $out;
    }

    /** The type `$name` reaches an expression join with from one arm: its
     *  pre-arm type when the arm left the kind it entered with (only narrowed),
     *  else what the arm bound. An object of a class that is not the entry class or one of its subtypes is a
     *  store, not a narrowing (`$ep = $infix` into a slot that entered as `Prefix`): it is what the arm bound.
     *  @param array<string, Type> $pre @param array<string, Type> $in */
    private function armBinding(string $name, array $pre, array $in, Type $out): Type
    {
        if (isset($pre[$name]) && isset($in[$name]) && $in[$name]->kind === $out->kind) {
            $ic = $in[$name]->class ?? '';
            $oc = $out->class ?? '';
            if ($out->kind !== Type::KIND_OBJ || $ic === '' || $oc === '' || $ic === $oc || $this->classImplementsT($oc, $ic)) { return $pre[$name]; }
        }
        return $out;
    }

    /** Pin `$name` a cell for the whole function when two paths hold it in
     *  representations with no raw word in common ({@see joinDisagrees}). */
    private function pinDisagreeing(string $name, Type $a, Type $b): bool
    {
        if (!$this->joinDisagrees($a, $b) || $this->sharedWordErased($name, $a, $b)) { return false; }
        if (isset($this->refPinnedLocals[$name]) || isset($this->globalBackedNames[$name])
            || ($this->inMainBody && isset($this->mainGlobalNames[$name]))) { return false; }
        if (!isset($this->cellLoopLocals[$name])) {
            $this->cellLoopLocals[$name] = true;
            $this->loopPromoGrew = true;
        }
        return true;
    }

    private function resetJumpState(): void
    {
        $this->jumpBreaks = [];
        $this->jumpConts = [];
        $this->jumpBreakSet = [];
        $this->jumpContSet = [];
        $this->jumpIsSwitch = [];
        $this->gotoPending = [];
        $this->labelStates = [];
    }

    private function pushJumpFrame(bool $isSwitch): void
    {
        $this->jumpBreaks[] = [];
        $this->jumpConts[] = [];
        $this->jumpBreakSet[] = false;
        $this->jumpContSet[] = false;
        $this->jumpIsSwitch[] = $isSwitch;
    }

    /** A loop body re-inferred: the edges the previous pass recorded are stale. */
    private function resetJumpFrame(): void
    {
        $i = \count($this->jumpIsSwitch) - 1;
        $this->jumpBreaks[$i] = [];
        $this->jumpConts[$i] = [];
        $this->jumpBreakSet[$i] = false;
        $this->jumpContSet[$i] = false;
    }

    /** Leave a frame: the `break` edges meet the state after the construct. */
    private function popJumpFrame(): void
    {
        $i = \count($this->jumpIsSwitch) - 1;
        if ($this->jumpBreakSet[$i]) {
            $this->localTypes = $this->joinLocals($this->localTypes, $this->jumpBreaks[$i]);
        }
        \array_pop($this->jumpBreaks);
        \array_pop($this->jumpConts);
        \array_pop($this->jumpBreakSet);
        \array_pop($this->jumpContSet);
        \array_pop($this->jumpIsSwitch);
    }

    /** The end of a loop body: the `continue` edges meet the back-edge state. */
    private function joinContinues(): void
    {
        $i = \count($this->jumpIsSwitch) - 1;
        if ($this->jumpContSet[$i]) {
            $this->localTypes = $this->joinLocals($this->localTypes, $this->jumpConts[$i]);
        }
    }

    private function noteJump(int $level, bool $isContinue): void
    {
        $i = \count($this->jumpIsSwitch) - ($level < 1 ? 1 : $level);
        if ($i < 0) { return; }
        if ($isContinue && !$this->jumpIsSwitch[$i]) {
            $this->jumpConts[$i] = $this->jumpContSet[$i]
                ? $this->joinLocals($this->jumpConts[$i], $this->localTypes) : $this->localTypes;
            $this->jumpContSet[$i] = true;
            return;
        }
        $this->jumpBreaks[$i] = $this->jumpBreakSet[$i]
            ? $this->joinLocals($this->jumpBreaks[$i], $this->localTypes) : $this->localTypes;
        $this->jumpBreakSet[$i] = true;
    }

    /** A `goto` to a label already passed can only pin (the label's reads are
     *  typed); the re-run the pin triggers types them on the cell. */
    private function noteGoto(string $label): void
    {
        if (isset($this->labelStates[$label])) {
            $this->joinLocals($this->labelStates[$label], $this->localTypes);
            return;
        }
        $this->gotoPending[$label] = isset($this->gotoPending[$label])
            ? $this->joinLocals($this->gotoPending[$label], $this->localTypes) : $this->localTypes;
    }

    private function noteLabel(string $name): void
    {
        if (isset($this->gotoPending[$name])) {
            $this->localTypes = $this->joinLocals($this->localTypes, $this->gotoPending[$name]);
            unset($this->gotoPending[$name]);
        }
        $this->labelStates[$name] = $this->localTypes;
    }

    /**
     * A store inside a `try` body: the catch can be entered right after it, so
     * the value it leaves meets every other state of the try (and the entry
     * map) at the catch — including one a later store undoes before the try's
     * end. Each open try frame keeps the first type it saw per name; a store
     * that disagrees with it pins the name the way {@see joinLocals} does.
     */
    private function noteTryStore(string $name): void
    {
        if (!isset($this->localTypes[$name])) { return; }
        $t = $this->localTypes[$name];
        $n = \count($this->tryStoreFrames);
        for ($i = 0; $i < $n; $i++) {
            $frame = $this->tryStoreFrames[$i];
            if (!isset($frame[$name])) {
                $frame[$name] = $t;
                $this->tryStoreFrames[$i] = $frame;
                continue;
            }
            $this->joinLocals([$name => $frame[$name]], [$name => $t]);
        }
    }

    /** An ERASED side of a join on a word another frame shares is that frame's
     *  raw write, not an erased value: the word's representation is what the
     *  two frames agree on ({@see InferScans::scanByRefCaptureWiden}), and one
     *  frame boxing it alone hands the other a tagged word it reads raw. */
    private function sharedWordErased(string $name, Type $a, Type $b): bool
    {
        return isset($this->sharedWordLocals[$name])
            && ($a->kind === Type::KIND_UNKNOWN || $b->kind === Type::KIND_UNKNOWN);
    }

    private function collectSharedWordLocals(FunctionDef $fn): void
    {
        $this->sharedWordLocals = [];
        foreach ($fn->params as $p) {
            if ($p->byRef) { $this->sharedWordLocals[$p->name] = true; }
        }
        $cl = $this->closureNodeByName[$fn->name] ?? null;
        if ($cl !== null) {
            $n = \count($cl->captures);
            for ($i = 0; $i < $n; $i++) {
                if (!($cl->captureByRef[$i] ?? false)) { continue; }
                $pn = $this->paramNameAt($fn, $i);
                if ($pn !== '') { $this->sharedWordLocals[$pn] = true; }
            }
        }
        // Only a closure literal binds a by-ref capture, so a body without one has nothing to walk for.
        if ($this->bodyHas($fn, Node::KIND_CLOSURE)) { $this->collectRefCapturedLocals($fn->body); }
    }

    private function collectRefCapturedLocals(Node $n): void
    {
        if ($n instanceof Closure_) {
            $i = 0;
            foreach ($n->captures as $c) {
                if (($n->captureByRef[$i] ?? false) && $c instanceof LoadLocal) {
                    $this->sharedWordLocals[$c->name] = true;
                }
                $i = $i + 1;
            }
        }
        foreach (Walk::children($n) as $c) { $this->collectRefCapturedLocals($c); }
    }

    /** Two reprs of one slot with no raw word in common — the pairs
     *  {@see loopMerge} and {@see planMergeShadow} box. */
    private function joinDisagrees(Type $a, Type $b): bool
    {
        if ($a->kind === Type::KIND_ARRAY && $b->kind === Type::KIND_ARRAY) {
            return self::nestingDisagrees($a, $b);
        }
        // Two objects with no common class or interface join to a CELL
        // ({@see unionTypes}) — the read past the merge dispatches by tag, so the
        // raw object word on each arm has to be boxed there: `$x = new P; if (…)
        // { $x = new Q; } get_class($x)` answered '' off the unboxed pointer.
        if ($a->kind === Type::KIND_OBJ && $b->kind === Type::KIND_OBJ) {
            return $a->class !== null && $b->class !== null && $a->class !== $b->class
                && $this->unionTypes($a, $b)->kind === Type::KIND_CELL;
        }
        // An all-object union is a raw object word too: beside another object it joins as
        // two objects do, beside anything else it boxes.
        $ao = $a->kind === Type::KIND_OBJ || $this->isObjectUnion($a);
        $bo = $b->kind === Type::KIND_OBJ || $this->isObjectUnion($b);
        if ($ao && $bo) { return $this->unionTypes($a, $b)->kind === Type::KIND_CELL; }
        if ($a->kind === $b->kind) { return false; }
        // A closure value and a closure literal's `obj<__closure_N>` handle are
        // one env pointer.
        if (\Compile\Mir\Ownership::isClosureValueType($a) && \Compile\Mir\Ownership::isClosureValueType($b)) { return false; }
        // An ERASED value (a bare-`array` result, an unknown receiver's return)
        // beside a scalar, a string, an object or a cell shares no raw word with
        // it either — the join typed `unknown` read a string as an array. The
        // erased side boxes by its runtime repr. Beside another ARRAY it rides
        // the same raw buffer word and stays raw.
        // A NULL beside it is no exception: an erased word of 0 is an int 0,
        // so the null has to be a tagged null for `is_null` to answer it.
        if ($a->kind === Type::KIND_UNKNOWN || $b->kind === Type::KIND_UNKNOWN) {
            $o = $a->kind === Type::KIND_UNKNOWN ? $b : $a;
            return $o->kind === Type::KIND_NULL || ($this->cellCarries($o) && !$o->isArray());
        }
        if ($a->kind === Type::KIND_NULL) { return $this->nullBoxesWith($b); }
        if ($b->kind === Type::KIND_NULL) { return $this->nullBoxesWith($a); }
        return $this->cellCarries($a) && $this->cellCarries($b);
    }

    /** Two arrays ride one raw buffer word, but a slot's drop walks the
     *  elements by the static NESTING (`vec[vec[string]]` releases each inner
     *  buffer as a `vecstr`, {@see EmitLlvmMemory::nestedArrFlavor}), so
     *  `$h = array_values($h); if (…) { $h = [$h]; }` — a cell element beside an
     *  inner raw array — has no element repr in common. An erased or empty side
     *  (`[]`, a bare-`array` result) states no nesting and agrees with any. */
    private static function nestingDisagrees(Type $a, Type $b): bool
    {
        $ka = self::nestingKey($a);
        $kb = self::nestingKey($b);
        return $ka !== '' && $kb !== '' && $ka !== $kb;
    }

    /** The nesting a slot drop reads off an array type: `arr` for a flat
     *  element, `arr:arr:<innermost kind>` per nested level; '' when an erased
     *  level leaves it unstated. */
    private static function nestingKey(Type $t): string
    {
        $el = $t->element;
        if ($el === null || $el->kind === Type::KIND_UNKNOWN) { return ''; }
        if ($el->kind !== Type::KIND_ARRAY) { return 'arr'; }
        $key = 'arr';
        $cur = $el;
        while ($cur !== null && $cur->kind === Type::KIND_ARRAY) {
            $key = $key . ':arr';
            $cur = $cur->element;
        }
        if ($cur === null || $cur->kind === Type::KIND_UNKNOWN) { return ''; }
        return $key . ':' . $cur->kind;
    }

    /** `$acc = []; … $acc += f();` where every other whole-value store of the
     *  name is ONE nested array type: the empty literal states no nesting
     *  ({@see nestingKey}) and holds nothing a type could contradict, so it
     *  binds as that type — the slot then has one element repr on every path
     *  instead of `vec[unknown]` beside `vec[vec[…]]`. Read off the stores'
     *  types from the previous run.
     *  @return array<string, Type> */
    private function emptyLitNesting(): array
    {
        $out = [];
        foreach ($this->elEmpty as $name => $unused) {
            if (isset($this->elBad[$name]) || !isset($this->elSeen[$name])) { continue; }
            $out[$name] = $this->elSeen[$name];
        }
        return $out;
    }

    /** Accumulators of {@see emptyLitNesting}, filled one node at a time by
     *  {@see noteEmptyLitStore} from the {@see InferScans::walkLocalFacts} walk.
     *  @var array<string, Type> */
    private array $elSeen = [];
    /** @var array<string, bool> */
    private array $elBad = [];
    /** @var array<string, bool> */
    private array $elEmpty = [];

    private function noteEmptyLitStore(Node $n): void
    {
        if ($n instanceof StoreLocal) {
            $name = $n->name;
            $v = $n->value;
            if ($v instanceof ArrayLit && \count($v->elements) === 0) {
                $this->elEmpty[$name] = true;
            } elseif (!isset($this->elBad[$name])) {
                $vt = $v->type;
                $k = $vt->isArray() ? self::nestingKey($vt) : '';
                if (!\str_contains($k, ':')) {
                    $this->elBad[$name] = true;
                } elseif (!isset($this->elSeen[$name])) {
                    $this->elSeen[$name] = $vt;
                } elseif (self::nestingKey($this->elSeen[$name]) !== $k
                    || $this->elSeen[$name]->isAssoc() !== $vt->isAssoc()) {
                    $this->elBad[$name] = true;
                }
            }
        }
    }

    /** A VALUE join (ternary arms, match arms, returns) of an ERASED value with
     *  a sibling it shares no raw word with ({@see joinDisagrees}): a null, a
     *  scalar, a string, a cell. The result is a cell; the erased arm boxes by
     *  its runtime repr. An object sibling is not one: there the UNKNOWN arm is
     *  the not-yet-inferred bottom the arm-deference rules resolve. */
    private function erasedJoinBoxes(Type $a, Type $b): bool
    {
        if ($a->kind !== Type::KIND_UNKNOWN && $b->kind !== Type::KIND_UNKNOWN) { return false; }
        $o = $a->kind === Type::KIND_UNKNOWN ? $b : $a;
        return $o->kind !== Type::KIND_OBJ && $this->joinDisagrees($a, $b);
    }

    /** A kind a cell carries by its tag: a scalar, a string, an array, an
     *  object or a closure ({@see EmitLlvmBuiltins::boxToCell} boxes it as an
     *  object). Two different ones in one slot share no raw word, and their
     *  union is `unknown` — a type with no representation. */
    private function cellCarries(Type $t): bool
    {
        return $this->isScalarOrCell($t) || $t->isArray() || $t->kind === Type::KIND_OBJ
            || $t->kind === Type::KIND_CLOSURE || $this->isObjectUnion($t);
    }

    private function isObjectUnion(Type $t): bool
    {
        if ($t->kind !== Type::KIND_UNION) { return false; }
        foreach ($t->atoms as $at) {
            if ($at->kind !== Type::KIND_OBJ) { return false; }
        }
        return true;
    }

    /** @param Node[] $stmts  Ends in return/throw: never reaches the join after it. */
    private static function stmtsDiverge(array $stmts): bool
    {
        $c = \count($stmts);
        if ($c === 0) { return false; }
        $k = $stmts[$c - 1]->kind;
        return $k === Node::KIND_RETURN || $k === Node::KIND_THROW;
    }

    private function widenNumeric(Type $a, Type $b): ?Type
    {
        $ak = $a->kind;
        $bk = $b->kind;
        $aNum = $ak === Type::KIND_INT || $ak === Type::KIND_FLOAT;
        $bNum = $bk === Type::KIND_INT || $bk === Type::KIND_FLOAT;
        if (!$aNum || !$bNum) { return null; }
        $wide = ($ak === Type::KIND_FLOAT || $bk === Type::KIND_FLOAT)
            ? Type::float_()
            : Type::int_();
        // A loop-carried `#[TypeDef]` keeps its tag when BOTH sides are the same
        // one. Widening to the BARE carrier would erase what the value is, and the
        // `$x->value` after the loop would then emit as an object property read at
        // offset 16 — a load through the scalar itself. A merge with a plain int
        // (or a different TypeDef) genuinely IS a plain number: tag dropped.
        $td = $a->typeDefClass();
        if ($td !== null && $td === $b->typeDefClass()) {
            return Type::typeDef($td, $wide);
        }
        return $wide;
    }

    /**
     * Merge a new stored value type into an array's running element type.
     * An unknown side defers to the known one (never lose a known type to an
     * empty `[]` or an unknown source — keeps a homogeneous nested array
     * concrete). Two KNOWN-but-different kinds that {@see unionTypes} collapses
     * to unknown become a CELL: the array is genuinely mixed, so each element
     * NaN-boxes its own tag (mirrors {@see inferArrayLit}'s heterogeneous case).
     */
    private function arrayElemMerge(?Type $cur, Type $vt): Type
    {
        // A homogeneous-null element cannot represent "present but null"
        // distinctly from "absent" in a raw slot (isset/`??` misread it) —
        // box it as a cell so the store emits box_null (mirrors inferArrayLit).
        if ($cur === null || $cur->kind === Type::KIND_UNKNOWN) {
            return $vt->kind === Type::KIND_NULL ? Type::cell() : $vt;
        }
        if ($vt->kind === Type::KIND_UNKNOWN) { return $cur; }
        // CELL is the TOP of the element lattice — once an array's slots are
        // NaN-boxed, a later concrete store cannot un-box the ones already
        // written. unionTypes has no way to know that (it sees two ordinary
        // types and picks the second when the first is a cell), so a
        // `$out[$k] = $mixed` followed by `$out['x'] = [1,2]` demoted the
        // element to `vec[int]` — and the function's whole return type with it,
        // which is what made a caller rebuild the boxed array as if its values
        // were raw (SIGSEGV) or read them raw (garbage floats).
        if ($cur->kind === Type::KIND_CELL) { return $cur; }
        // Two closure values are ONE representation — the raw env pointer a
        // `Closure` slot holds — whether spelled `closure` or a literal's own
        // `obj<__closure_N>`. The union has no such member and fell to a cell,
        // so `$hooks[] = $this->make()` into a `Closure[]` boxed every slot.
        if ($this->isClosureElemType($cur) && $this->isClosureElemType($vt)) {
            return $cur->kind === Type::KIND_OBJ && $vt->kind === Type::KIND_OBJ
                && ($cur->class ?? '') === ($vt->class ?? '') ? $cur : Type::closure();
        }
        $u = $this->unionTypes($cur, $vt);
        if ($u->kind === Type::KIND_UNKNOWN || $u->kind === Type::KIND_NULL) { return Type::cell(); }
        return $u;
    }

    private function isClosureElemType(Type $t): bool
    {
        if ($t->kind === Type::KIND_CLOSURE) { return true; }
        if ($t->kind !== Type::KIND_OBJ) { return false; }
        $c = $t->class ?? '';
        return $c === 'Closure' || \str_starts_with($c, '__closure_');
    }

    /** Backing kind via a typed param (self-host slot offset). */
    private function edBacking(\Compile\Mir\EnumDef $ed): string
    {
        return $ed->backing;
    }

    /**
     * Type of a base-typed read of `$prop` that only subclasses of `$base`
     * declare, or null when none does: the JOIN of every declaration reachable
     * from `$base`. Siblings may declare the name with unrelated types
     * (`IntLiteral::$value` int, `Spread::$value` Expr), and the runtime object
     * is any of them — the first declaration found typed `$expr->value` int and
     * boxed an object pointer as an integer. Kinds that disagree join to a
     * cell, which the emitter reads per holder class and boxes by the slot.
     */
    private function subclassPropType(string $base, string $prop): ?Type
    {
        if (!isset($this->descendantsIdx[$base])) {
            $sub = [];
            foreach ($this->classes as $cd) {
                if ($cd->name !== $base && $this->classExtends($cd->name, $base)) { $sub[] = $cd->name; }
            }
            $this->descendantsIdx[$base] = $sub;
        }
        $types = [];
        foreach ($this->descendantsIdx[$base] as $cn) {
            $cd = $this->classes[$cn];
            if ($cd->propertyOffset($prop) < 0) { continue; }
            // An untyped declaration still holds the slot: it joins as unknown.
            $types[] = $cd->propertyTypes[$prop] ?? Type::unknown();
        }
        return $this->joinPropTypes($types);
    }

    /**
     * Join of several declarations of one property name: all objects → their
     * union, all the same type → that type, anything else → cell. An enum
     * slot is no plain object pointer; it joins only with its own type. The
     * emitter answers the same join ({@see \Compile\Mir\Ownership::subclassPropHolder}).
     *
     * @param Type[] $types
     */
    private function joinPropTypes(array $types): ?Type
    {
        if (\count($types) === 0) { return null; }
        $allObj = true;
        foreach ($types as $t) {
            if ($t->kind !== Type::KIND_OBJ || isset($this->enums[$t->class ?? ''])) { $allObj = false; break; }
        }
        if ($allObj) { return $this->objUnion($types); }
        $first = $types[0];
        $fs = $first->toString();
        foreach ($types as $t) {
            if ($t->toString() !== $fs) { return Type::cell(); }
        }
        return $first;
    }

    /**
     * {@see Type::union} for arms this pass knows the classes of. An ENUM case
     * is carried as its ORDINAL, not a pointer, so a union that names an enum
     * next to another class has no representation — `E::B` and `F::Z` are both
     * ordinal 1, and every consumer (var_dump, a boxed return, `==`) read the
     * ordinal as an object pointer and faulted. Such a join is a `cell`: each
     * arm boxes its own case singleton ({@see EmitLlvmBuiltins::boxToCell}).
     *
     * @param Type[] $arms
     */
    private function objUnion(array $arms): Type
    {
        $u = Type::union($arms);
        if ($u->kind === Type::KIND_UNKNOWN) {
            // more classes than a static union carries (symfony's HttpException::fromStatusCode: fourteen subclasses in one
            // `match`): their nearest common base or interface, else a cell — `unknown` rode the arms as raw words
            /** @var string[] $cls */
            $cls = [];
            foreach ($arms as $a) {
                foreach ($a->kind === Type::KIND_UNION ? $a->atoms : [$a] as $at) {
                    if ($at->kind !== Type::KIND_OBJ || ($at->class ?? '') === '') { return $u; }
                    if (isset($this->enums[$at->class])) { return Type::cell(); }
                    $cls[] = (string)$at->class;
                }
            }
            $lca = $cls[0];
            $iface = $cls[0];
            foreach ($cls as $c) {
                $lca = $lca === '' ? '' : ($c === $lca ? $lca : $this->commonAncestor($lca, $c));
                $iface = $iface === '' ? '' : ($c === $iface ? $iface : $this->commonInterface($iface, $c));
            }
            if ($lca !== '') { return Type::obj($lca); }
            return $iface !== '' ? Type::obj($iface) : Type::cell();
        }
        if ($u->kind !== Type::KIND_UNION) { return $u; }
        foreach ($u->atoms as $a) {
            if (isset($this->enums[$a->class ?? ''])) { return Type::cell(); }
        }
        return $u;
    }

    private function unionPropType(Type $u, string $prop): ?Type
    {
        $types = [];
        foreach ($u->atoms as $atom) {
            $cd = $this->classes[$atom->class ?? ''] ?? null;
            if ($cd === null) { continue; }
            if ($cd->propertyOffset($prop) >= 0) {
                $pt = $cd->propertyTypes[$prop] ?? Type::unknown();
                // a bare `array` hint erases the element, not the array (as inferPropertyAccess reads one class)
                if ($pt->kind === Type::KIND_UNKNOWN && ($cd->propertyArrayHinted[$prop] ?? false)) { $pt = Type::vec(Type::unknown()); }
                $types[] = $pt;
                continue;
            }
            // An arm that does not declare it may still hold it in a subclass.
            $sub = $this->subclassPropType($cd->name, $prop);
            if ($sub !== null) { $types[] = $sub; }
        }
        return $this->joinPropTypes($types);
    }

    /** Whether class `$name` transitively extends `$base`. */
    private function classExtends(string $name, string $base): bool
    {
        $cur = $name;
        while ($cur !== '' && isset($this->classes[$cur])) {
            $p = $this->classes[$cur]->parent;
            if ($p === $base) { return true; }
            $cur = $p;
        }
        return false;
    }

    /**
     * {@see Type::unionWith}, but two DISTINCT object classes lift to their
     * nearest common base instead of collapsing to `unknown` — so a
     * heterogeneous array of `ClassStmt|FuncStmt` types as `obj<Stmt>` and a
     * base-typed `$stmt->decl` resolves the subclass field via the existing
     * subclass-prop fallback. The class map is needed for the ancestor walk,
     * so this lives here rather than on the (map-less) Type value object.
     */
    private function unionTypes(Type $a, Type $b): Type
    {
        if ($a->kind === Type::KIND_OBJ && $b->kind === Type::KIND_OBJ
            && $a->class !== null && $b->class !== null && $a->class !== $b->class) {
            $lca = $this->commonAncestor($a->class, $b->class);
            if ($lca !== '') { return Type::obj($lca); }
            // No common base class — a shared interface still types the union
            // enough for virtual dispatch (`[new D, new C]` of two `A`s →
            // obj<A>, so `$arr[0]->m()` resolves through A).
            $iface = $this->commonInterface($a->class, $b->class);
            if ($iface !== '') { return Type::obj($iface); }
            // Nothing in common: the honest top for "an object of one of several
            // unrelated classes" is a CELL, not `unknown`. A cell is
            // self-describing — it carries the object tag, so `instanceof` /
            // get_class / gettype dispatch on it — while `unknown` rides RAW and
            // is indistinguishable from an int at every consumer.
            //
            // This is what broke symfony: `[new InputArgument(…), new
            // InputOption(…), …]` typed its element `unknown`, so the literal
            // stored RAW pointers and stamped no repr bits, while the `mixed[]`
            // parameter it was passed to said cells. The foreach then bound
            // `$item` as a cell and `instanceof`, which requires the OBJECT tag,
            // answered false for EVERY element — every option was sorted into
            // $arguments and every argument lookup missed.
            return Type::cell();
        }
        // A CELL joined with an OBJECT stays a CELL. The cell already describes
        // any object at runtime (it carries the tag), so collapsing to `unknown`
        // throws away strictly more than it keeps — and it happened on the THIRD
        // element of a heterogeneous literal, undoing the cell the first two had
        // just established: `[new A, new B]` was vec[cell] but
        // `[new A, new B, new B]` was vec[unknown]. symfony's default input
        // definitions are 3–7 elements long, so they always took the bad path.
        if (($a->kind === Type::KIND_CELL && $b->kind === Type::KIND_OBJ)
            || ($a->kind === Type::KIND_OBJ && $b->kind === Type::KIND_CELL)) {
            return Type::cell();
        }
        // Two arrays join element-/key-wise through THIS hierarchy-aware union so
        // a vec of two object subclasses lifts to vec[common-base] instead of
        // vec[unknown] (Type::unionWith can't reach the class hierarchy). Without
        // this, `for(){ if(){ $a[]=new Circle; } else { $a[]=new Square; } }`
        // erases the element on the loop back-edge merge → `$s->area()` reads a
        // raw bit pattern. An unknown element defers to the known side (never
        // lose a known type to an empty `[]`/loop-entry unknown). Restrict to an
        // OBJECT element pair — joining scalar elements stays with Type::unionWith
        // (a numeric-cell merge etc. has its own discipline we must not perturb).
        if ($a->kind === Type::KIND_ARRAY && $b->kind === Type::KIND_ARRAY
            && $a->element !== null && $b->element !== null
            && $a->element->kind === Type::KIND_OBJ
            && $b->element->kind === Type::KIND_OBJ) {
            $elem = $this->unionTypes($a->element, $b->element);
            $bothVecKeys = $a->key === null && $b->key === null;
            if ($bothVecKeys) { return Type::vec($elem); }
            $key = $a->key ?? Type::string_();
            return Type::assoc($key, $elem);
        }
        // Two arrays where either side carries a CELL (dynamic int-or-string)
        // key keep the cell-keyed assoc shape through the merge — e.g. a loop
        // back-edge join of `assoc[cell,unknown]` (loop entry) and
        // `assoc[cell,V]` (after `$o[$k]=…`). Collapsing to a vec (unionWith)
        // would make a downstream foreach read string keys as raw ints.
        if ($a->kind === Type::KIND_ARRAY && $b->kind === Type::KIND_ARRAY
            && (($a->key !== null && $a->key->kind === Type::KIND_CELL)
                || ($b->key !== null && $b->key->kind === Type::KIND_CELL))) {
            $ae = $a->element ?? Type::unknown();
            $be = $b->element ?? Type::unknown();
            $elem = $ae->kind === Type::KIND_UNKNOWN ? $be
                : ($be->kind === Type::KIND_UNKNOWN ? $ae : $ae->unionWith($be));
            return Type::assoc(Type::cell(), $elem);
        }
        return $a->unionWith($b);
    }

    /** A supertype of `$a` (interface or ancestor, transitively) that `$b` also
     *  implements, or '' — used to unify two unrelated object types. */
    private function commonInterface(string $a, string $b): string
    {
        $seen = [];
        $stack = [$a];
        /** @var string[] $common */
        $common = [];
        while ($stack !== []) {
            $c = \array_pop($stack);
            if ($c === '' || isset($seen[$c])) { continue; }
            $seen[$c] = true;
            // `$c` (including `$a` itself, when `$b` is a subtype of `$a`) is a
            // common supertype if `$b` also conforms to it. The MOST SPECIFIC one
            // answers: `Error | BadMethodCallException` is a Throwable, not the
            // Stringable the walk may meet first (whose implementors add every
            // `__toString` class, `__call` forwarders among them, to a dispatch).
            if ($this->classImplementsT($b, $c)) { $common[] = $c; continue; }
            $cd = $this->classes[$c] ?? null;
            // An interface climbs its `extends` list: `DeprecatedOption extends
            // Option` beside `Option` is an Option, not a cell.
            if ($cd === null) {
                foreach ($this->interfaceAncestors[$c] ?? [] as $ia) { $stack[] = $ia; }
                continue;
            }
            if ($cd->parent !== '') { $stack[] = $cd->parent; }
            foreach ($cd->interfaces as $i) { $stack[] = $i; }
        }
        foreach ($common as $c) {
            $below = true;
            foreach ($common as $d) {
                if ($d !== $c && !$this->classImplementsT($c, $d)) { $below = false; break; }
            }
            if ($below) { return $c; }
        }
        return $common[0] ?? '';
    }

    /** Nearest common ancestor of two class names (inclusive), '' if disjoint. */
    private function commonAncestor(string $a, string $b): string
    {
        $anc = [$a => true];
        $cur = $a;
        while (isset($this->classes[$cur]) && $this->classes[$cur]->parent !== '') {
            $cur = $this->classes[$cur]->parent;
            $anc[$cur] = true;
        }
        $cur = $b;
        if (isset($anc[$cur])) { return $cur; }
        while (isset($this->classes[$cur]) && $this->classes[$cur]->parent !== '') {
            $cur = $this->classes[$cur]->parent;
            if (isset($anc[$cur])) { return $cur; }
        }
        return '';
    }

    /** Return type of `$method` across a union's atoms — the agreed type when
     *  every atom that HAS the method resolves it to the same kind, else null
     *  (unresolved). An atom lacking the method is an unreachable arm: calling
     *  `$x->m()` when the runtime `$x` is that class fatals in PHP, so the only
     *  non-fatal runtime types are the ones that declare it. This lets a broad
     *  `new $cls()` union (every ctor-arity match) still type `->m()` from the
     *  members that actually implement it, instead of erasing to unknown. */
    private function unionMethodReturn(Type $u, string $method): ?Type
    {
        /** @var Type $found */
        $found = null;
        foreach ($u->atoms as $atom) {
            $cls = $this->resolveMethodClass($atom->class ?? '', $method);
            if ($cls === '') { continue; }
            $sig = $this->sigs[$cls . '__' . $method] ?? null;
            if ($sig === null) {
                $sig = $this->concreteOverrideSig($cls, $method);
            }
            if ($sig === null) { return null; }
            if ($found === null) { $found = $sig; }
            elseif ($found->kind !== $sig->kind
                || ($found->kind === Type::KIND_OBJ && $found->class !== $sig->class)) { return Type::cell(); }
        }
        return $found;
    }

    /** Return type of `$method` when every class declaring it agrees on the
     *  kind — usable for a cell receiver whose runtime class is unknown. A CELL
     *  when implementers disagree (the dispatch boxes each arm's return by its own
     *  type — emitMethodCall's per-arm boxing — so a cell-typed consumer reads a
     *  self-describing value, not a raw pointer). Null when the method is absent. */
    private function cellMethodReturn(string $method): ?Type
    {
        /** @var Type $found */
        $found = null;
        $first = null;
        $shapeDiffers = false;
        foreach ($this->declarersOf($method) as $cn) {
            $sig = $this->sigs[$cn . '__' . $method] ?? null;
            if ($sig === null) { continue; }
            if ($found === null) { $found = $sig; $first = $sig; }
            elseif ($found->kind !== $sig->kind
                || ($found->kind === Type::KIND_OBJ && $found->class !== $sig->class)) { return Type::cell(); }
            // Arrays of different ELEMENT shapes share a word, not a view: the
            // first declarer's `string[]` read `ReflectionClass::getMethods()`'s
            // objects as strings, and symfony Route::getMethods()'s strings as
            // objects ({@see virtualReturnJoin} joins the same way).
            elseif ($sig->kind === Type::KIND_ARRAY && $first !== null
                && $this->elemReprShape($sig) !== $this->elemReprShape($first)) {
                $shapeDiffers = true;
                $found = $found->unionWith($sig);
            }
        }
        // A class that only answers the name through `__call` (a tap proxy) can
        // be the receiver too, and what it returns is its own: the declarers'
        // type would be a false claim about that answer.
        if ($found !== null && $this->magicOnlyClassExists($method)) { return Type::cell(); }
        return $shapeDiffers ? $found->withElement(Type::unknown()) : $found;
    }

    /** @var array<string, bool> */
    private array $magicOnlyCache = [];

    /** Does some class answer `$method` ONLY through `__call` (neither declares nor inherits it)? */
    private function magicOnlyClassExists(string $method): bool
    {
        if (isset($this->magicOnlyCache[$method])) { return $this->magicOnlyCache[$method]; }
        $found = false;
        foreach ($this->classes as $cd) {
            if ($this->resolveMethodClass($cd->name, $method) === ''
                && $this->classDefinesMagic($cd->name, '__call')) { $found = true; break; }
        }
        $this->magicOnlyCache[$method] = $found;
        return $found;
    }

    /**
     * The classes that declare `$method` themselves, in class-table order.
     *
     * Asked per call site on a cell or interface receiver, and every asker
     * walked the whole class table — classes × sites hash probes, ~6 s of
     * php-cs-fixer's front end. The answer depends on the method alone.
     *
     * @return string[]
     */
    private function declarersOf(string $method): array
    {
        if (!$this->declarersBuilt) {
            $this->declarersBuilt = true;
            foreach ($this->classes as $cd) {
                foreach ($cd->methodNames as $mn => $unused) { $this->declarersIdx[(string)$mn][] = $cd->name; }
            }
        }
        return $this->declarersIdx[$method] ?? [];
    }

    /** Return type of iterator method `$m` on `$class`, resolving an interface
     *  iterClass via any implementer; `$dflt` when unresolved. */
    private function iterMethodReturn(string $class, string $m, Type $dflt): Type
    {
        // Implementers that disagree (an interface iterClass over several
        // iterators) answer what the dispatched call answers.
        $joined = $this->virtualReturnJoin($class, $m);
        if ($joined !== null) { return $joined; }
        $c = $this->resolveMethodClass($class, $m);
        if ($c === '') {
            foreach ($this->declarersOf($m) as $cn) { $c = $cn; break; }
        }
        if ($c !== '' && isset($this->sigs[$c . '__' . $m])) { return $this->sigs[$c . '__' . $m]; }
        return $dflt;
    }

    /**
     * @param array<string, Type> $a
     * @param array<string, Type> $b
     * @return array<string, Type>
     */
    private function mergeLocals(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $name => $type) {
            if (isset($b[$name])) {
                // A name planMergeShadow promoted at this if/else carries a
                // NaN-boxed cell past the merge (its branches got a self-boxing
                // store) — type post-merge reads cell so they dispatch by tag.
                if (isset($this->cellMergeLocals[$name])) {
                    // int|float merge → a numeric cell (arith-able past the if).
                    $out[$name] = $this->unifyToCell($type, $b[$name]);
                } elseif ($type->kind === Type::KIND_NULL && $this->isConcretePointerKind($b[$name])) {
                    // `$x = null; if (…) { $x = [1]; }`: a POINTER's null rides
                    // raw as ptr 0 (the loop merge keeps the body type the same
                    // way, {@see $nullLoopLocals}). The union collapsed to
                    // `unknown`, whose null a consumer boxed as int(0).
                    $out[$name] = $b[$name];
                } elseif ($b[$name]->kind === Type::KIND_NULL && $this->isConcretePointerKind($type)) {
                    $out[$name] = $type;
                } else {
                    $out[$name] = $this->unionTypes($type, $b[$name]);
                }
            } elseif (\strpos($name, "->") === false) {
                // One-sided REAL local survives; a one-sided property-path
                // narrowing ("local->prop") is transient — drop it so it does
                // not flow past the branch (else a later reassign of that prop
                // is read at the stale narrowed type → a cell mis-unboxed).
                $out[$name] = $type;
            }
        }
        foreach ($b as $name => $type) {
            if (!isset($a[$name]) && \strpos($name, "->") === false) {
                $out[$name] = $type;
            }
        }
        return $out;
    }
}
