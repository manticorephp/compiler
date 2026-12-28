<?php

namespace Compile\Native;

use Compile\Mir\ArrayAccess_;
use Compile\Mir\Call;
use Compile\Mir\Closure_;
use Compile\Mir\Foreach_;
use Compile\Mir\ForeachRefScope;
use Compile\Mir\FunctionDef;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\RefAddr_;
use Compile\Mir\RefAlias_;
use Compile\Mir\RefBind_;
use Compile\Mir\RefCell_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StaticProp_;
use Compile\Mir\StaticLocalDecl_;
use Compile\Mir\StoreLocal;
use Compile\Mir\Type;
use Compile\Mir\Unset_;

/**
 * Storage class of every local of one function (docs/design/native/references.md §2.1), a pure
 * function of the MIR and the callees' parameters:
 *
 * - V (absent from {@see $addressed} / {@see $spilled}): a vreg;
 * - S: passed to a by-ref parameter the callee does not keep — copied into a frame slot across
 *   that call only;
 * - A: lives in memory, reached through an `addr` vreg — a by-ref parameter, a module cell
 *   (`global` / `static`: a static box), an alias / `&f()` endpoint (a frame box), the value
 *   variable of a scoped by-ref foreach (the element's address).
 *
 * Forms that need REF cells, property references or closures are refused here, naming the node.
 */
final class RefPlan
{
    /** @var array<string, bool> A names */
    public array $addressed = [];
    /** @var array<string, bool> S names */
    public array $spilled = [];
    /** @var array<string, bool> */
    public array $byRefParam = [];
    /** @var array<string, string> module-cell name → its cell global (`@g_x`) */
    public array $cell = [];
    /** @var array<string, string> static local → its once-init guard global */
    public array $guard = [];
    /** @var array<string, bool> A names with a frame box made at entry */
    public array $boxed = [];
    /** @var array<string, bool> A names that own a count on their binding (`own` vreg): boxed, rebound or unset */
    public array $owning = [];
    /** @var array<string, bool> value variables of scoped by-ref foreach loops */
    public array $scopedVar = [];
    /** @var array<int, bool> spl_object_id of each scoped by-ref Foreach_ */
    public array $scoped = [];
    /** @var array<string, bool> names whose binding may be a non-box address (a by-ref param, an element) */
    public array $nonBox = [];
    /** @var array<string, Type> the type every holder of an A name agrees on */
    public array $binding = [];
    /** @var array<int, array<int, string>> `[target, source]` of every alias */
    public array $aliases = [];
    /** @var array<string, bool> names an alias / `=&` binds or shares (an `unset` of a main-scope global must not drop their value) */
    public array $mainAliased = [];
    /** @var array<string, bool> names bound to a cell slot by `$r = &…` (a cell local whatever the front end types its stores) */
    public array $cellBound = [];
    /**
     * @var array<string, ?Type> names bound only by `$r = &$o->p` to typed properties of one declared type kind
     * (Program::$tref): that type (null once another binding reaches the name). The box's type sources keep its value of that class.
     */
    public array $trefType = [];
    /** @var array<string, bool> by-ref params whose callers hand a box ({@see keeps}) */
    public array $kept = [];
    /** @var array<string, bool> locals a `RefCell_` takes a reference to (`[&$x]`, `$a[] = &$x`): their binding must be a box */
    public array $refCellSrc = [];

    /** @var array<string, bool> locals an array literal / store references (`[&$x]`): a REF cell shares their box, so it holds a cell */
    public array $refCellLit = [];

    /** @var array<int, int> argument position a dynamic call of this function may hand by reference → the fewest arguments such a target requires (LowerClosures::dynRefPos) */
    public static array $dynRef = [];
    /** @var array<int, int> the same for a callee typed Closure ({@see LowerClosures::dynRefPos}) */
    public static array $dynRefClosure = [];

    /** @var array<string, bool> `$r = &f()` targets bound to a slot's box (Program::$cellRet): a cell whatever the call's type */
    public array $cellRetBound = [];

    private function callee(string $name): ?FunctionDef
    {
        return ($this->calleeOf)($name);
    }

    /**
     * @param \Closure $calleeOf (string): ?FunctionDef -- a lookup, not the map: passed as an array, the whole
     *     program's callee map was converted into a copy for every function lowered
     * @param \Closure $targets (Node): FunctionDef[] -- the bodies a method / static / constructor call can reach
     */
    public function __construct(private FunctionDef $fd, private \Closure $calleeOf, private \Closure $targets, int $capN = 0)
    {
        foreach ($fd->params as $i => $p) {
            if ($p->byRef) {
                $this->addressed[$p->name] = true;
                $this->byRefParam[$p->name] = true;
                if ($i < $capN || self::keeps($fd, $p)) {
                    // every caller hands a box (references.md §2.3; a by-ref closure capture: the literal's box): the body may keep it
                    $this->kept[$p->name] = true;
                } else {
                    $this->nonBox[$p->name] = true;
                }
                $this->binding[$p->name] = $p->type;
            }
        }
        /** @var array<string, bool> $byRefArgs */
        $byRefArgs = [];
        $this->scan($fd->body, $byRefArgs);
        foreach ($byRefArgs as $name => $_) {
            if (!isset($this->addressed[$name])) {
                $this->spilled[$name] = true;
            }
        }
        foreach ($this->owning as $name => $_) {
            if (!isset($this->addressed[$name])) {
                unset($this->owning[$name]);
            }
        }
        foreach ($this->addressed as $name => $_) {
            if (!isset($this->byRefParam[$name]) && !isset($this->cell[$name]) && !isset($this->scopedVar[$name])) {
                $this->boxed[$name] = true;
                $this->owning[$name] = true;
            }
        }
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($this->aliases as $pr) {
                if (isset($this->nonBox[$pr[1]]) && !isset($this->nonBox[$pr[0]])) {
                    $this->nonBox[$pr[0]] = true;
                    $grew = true;
                }
                foreach ([0, 1] as $i) {
                    $from = $pr[1 - $i];
                    if (isset($this->binding[$from]) && !isset($this->binding[$pr[$i]])) {
                        $this->binding[$pr[$i]] = $this->binding[$from];
                        $grew = true;
                    }
                }
            }
        }
    }

    /**
     * `$name` and every name an alias (`$a = &$b`) of `$body` binds to its box, transitively.
     * @return array<string, bool>
     */
    public static function aliasNames(Node $body, string $name): array
    {
        /** @var array<string, string[]> $to */
        $to = [];
        /** @var Node[] $stack */
        $stack = [$body];
        while ($stack !== []) {
            $n = \array_pop($stack);
            if ($n instanceof RefAlias_) {
                $to[$n->target][] = $n->source;
                $to[$n->source][] = $n->target;
            }
            foreach ($n->children() as $c) {
                $stack[] = $c;
            }
        }
        /** @var array<string, bool> $seen */
        $seen = [$name => true];
        /** @var string[] $todo */
        $todo = [$name];
        while ($todo !== []) {
            foreach ($to[\array_pop($todo)] ?? [] as $o) {
                if (!isset($seen[$o])) {
                    $seen[$o] = true;
                    $todo[] = $o;
                }
            }
        }
        return $seen;
    }

    /**
     * Does `$fd` keep by-ref param `$p` beyond the call, so its callers must hand a box? The front end's `refKept`
     * (stored as a REF cell, captured, …), or a by-ref function returning it by reference (`return $p;` or an alias of it, plan M6.7:
     * computed here, no MIR change). A generator keeps every by-ref param: its frame outlives the call.
     */
    public static function keeps(FunctionDef $fd, \Compile\Mir\Param $p): bool
    {
        if ($p->refKept || ($p->byRef && $fd->isGenerator)) {
            return true;
        }
        if (!$p->byRef || !self::retBox($fd)) {
            return false;
        }
        $names = self::aliasNames($fd->body, $p->name);
        /** @var Node[] $stack */
        $stack = [$fd->body];
        while ($stack !== []) {
            $n = \array_pop($stack);
            if ($n instanceof \Compile\Mir\Return_ && $n->value instanceof LoadLocal && isset($names[$n->value->name])) {
                return true;
            }
            if ($n instanceof Closure_) {
                continue;
            }
            foreach ($n->children() as $c) {
                $stack[] = $c;
            }
        }
        return false;
    }

    /** Does a call of `$fd` answer a box? A by-ref function; a by-ref generator answers its Generator (it yields boxes). */
    public static function retBox(FunctionDef $fd): bool
    {
        return $fd->returnsByRef && !$fd->isGenerator;
    }

    private function byValueParam(string $name): bool
    {
        foreach ($this->fd->params as $p) {
            if ($p->name === $name) {
                return !$p->byRef;
            }
        }
        return false;
    }

    public function isA(string $name): bool
    {
        return isset($this->addressed[$name]);
    }

    private function refuse(string $what): never
    {
        throw new \RuntimeException('native: ' . $this->fd->name . ': unsupported reference: ' . $what);
    }

    /** `$name` binds the boxes a by-ref generator yields, one per element: an owning A name of a cell. */
    private function genBound(string $name): void
    {
        $this->addressed[$name] = true;
        $this->owning[$name] = true;
        $this->mainAliased[$name] = true;
        $this->cellBound[$name] = true;
        $this->binding[$name] = Type::cell();
    }

    /** @param array<string, bool> $byRefArgs */
    private function scan(Node $n, array &$byRefArgs): void
    {
        $dynRef = $n instanceof \Compile\Mir\Invoke_ && Lower::closureCallee($n) ? self::$dynRefClosure : self::$dynRef;
        if ($n instanceof \Compile\Mir\Invoke_ && $dynRef !== []) {
            // a dynamic call hands a variable some target takes by reference as a REF cell of its box (LowerClosures::dynRefArg)
            foreach ($n->args as $i => $a) {
                if (isset($dynRef[$i]) && \count($n->args) >= $dynRef[$i] && $a instanceof LoadLocal && $a->type->kind === Type::KIND_CELL && $a->name !== 'this') {
                    $this->addressed[$a->name] = true;
                    $this->mainAliased[$a->name] = true;
                    $this->refCellSrc[$a->name] = true;
                }
                // an element of a by-value cell PARAM: the REF cell promotes the element, separating the param's array — the
                // param lives in a box that co-owns its value, so the separation never releases the caller's count
                $root = $a;
                while ($root instanceof ArrayAccess_) {
                    $root = $root->array;
                }
                if (isset($dynRef[$i]) && \count($n->args) >= $dynRef[$i] && $root !== $a && $root instanceof LoadLocal && $root->type->kind === Type::KIND_CELL
                    && $root->name !== 'this' && $this->byValueParam($root->name)) {
                    $this->addressed[$root->name] = true;
                    $this->mainAliased[$root->name] = true;
                    $this->refCellSrc[$root->name] = true;
                }
            }
        }
        if ($n instanceof Foreach_ && $n->byRef) {
            $this->trefType[$n->valueVar] = null;
        }
        if ($n instanceof StaticLocalDecl_) {
            $this->trefType[$n->name] = null;
            $this->addressed[$n->name] = true;
            $this->cell[$n->name] = $n->cell;
            if ($n->guard !== '') {
                $this->guard[$n->name] = $n->guard;
            }
            $this->binding[$n->name] ??= $n->type;
        } elseif ($n instanceof RefAlias_) {
            $this->trefType[$n->target] = null;
            $this->trefType[$n->source] = null;
            $this->addressed[$n->target] = true;
            $this->addressed[$n->source] = true;
            $this->owning[$n->target] = true;
            $this->aliases[] = [$n->target, $n->source];
            $this->mainAliased[$n->target] = true;
            $this->mainAliased[$n->source] = true;
        } elseif ($n instanceof RefBind_) {
            // (the call node in a local: a dynamic call's argument a target might take by reference is then a variable)
            $bound = $n->call;
            $one = $bound instanceof Call ? $this->callee($bound->function) : null;
            $fds = $bound instanceof Call ? ($one !== null ? [$one] : [])
                : ($this->targets)($bound);
            $ok = $fds !== [];
            foreach ($fds as $tfd) {
                $ok = $ok && self::retBox($tfd);
            }
            if ($bound instanceof \Compile\Mir\Invoke_ && $bound->type->kind === Type::KIND_CELL) {
                // `$r = &$f()`: bound at run time to the box a by-ref target's thunk answers, else a fresh one
                // (MemoryAbi::THUNK_REF_ARGC); a box of a cell either way
                $this->addressed[$n->target] = true;
                $this->owning[$n->target] = true;
                $this->cellRetBound[$n->target] = true;
                $this->cellBound[$n->target] = true;
                $this->binding[$n->target] = Type::cell();
                $this->trefType[$n->target] = null;
                $fds = [];
                $ok = true;
            }
            if (!$ok) {
                $this->refuse('$' . $n->target . ' = &' . $n->call->kind . ' (needs a by-ref function call)');
            }
            $this->addressed[$n->target] = true;
            $this->owning[$n->target] = true;
            $cellRet = false;
            foreach ($fds as $tfd) {
                $cellRet = $cellRet || isset(Program::$cellRet[$tfd->name]);
            }
            if ($cellRet) {
                // a slot's box (Program::$cellRet): a cell, read as the call's class while every binding agrees
                $this->cellRetBound[$n->target] = true;
                $this->cellBound[$n->target] = true;
                $this->binding[$n->target] = Type::cell();
                $prev = \array_key_exists($n->target, $this->trefType) ? $this->trefType[$n->target] : $n->call->type;
                $this->trefType[$n->target] = $prev !== null && $prev->kind === $n->call->type->kind && $n->call->type->kind !== Type::KIND_CELL ? $n->call->type : null;
            } elseif (!($bound instanceof \Compile\Mir\Invoke_)) {
                $this->trefType[$n->target] = null;
                $this->binding[$n->target] ??= $n->call->type;
            }
        } elseif ($n instanceof RefAddr_ && $n->lvalue instanceof ArrayAccess_ && $n->lvalue->array->type->isGenerator()) {
            // `foreach (gen() as $k => &$v)` bound per element: `$v` binds the box the by-ref generator yielded (a cell)
            $this->genBound($n->target);
        } elseif ($n instanceof RefAddr_) {
            if (!($n->lvalue instanceof StaticProp_) && !($n->lvalue instanceof ArrayAccess_) && !($n->lvalue instanceof \Compile\Mir\PropertyAccess_)
                && !($n->lvalue instanceof \Compile\Mir\DynProp_)) {
                $this->refuse('$' . $n->target . ' = &' . $n->lvalue->kind);
            }
            $this->addressed[$n->target] = true;
            $this->owning[$n->target] = true;
            $this->mainAliased[$n->target] = true;
            $this->binding[$n->target] ??= $n->lvalue->type;
            $lv = $n->lvalue;
            $typed = $lv instanceof \Compile\Mir\PropertyAccess_ && isset(Program::$tref[($lv->object->type->class ?? '') . '::' . $lv->property]);
            if ($lv->type->kind === Type::KIND_CELL || $typed) {
                // a typed property a reference is taken to is stored as a cell (Program::$tref)
                $this->cellBound[$n->target] = true;
                $this->binding[$n->target] = Type::cell();
                $prev = \array_key_exists($n->target, $this->trefType) ? $this->trefType[$n->target] : $lv->type;
                $this->trefType[$n->target] = $typed && $prev !== null && $prev->kind === $lv->type->kind ? $lv->type : null;
            }
        } elseif ($n instanceof RefCell_) {
            $src = $n->refSource;
            if ($src instanceof LoadLocal) {
                // the REF cell shares the local's box: the local lives in one (a frame box, or its module cell)
                $this->addressed[$src->name] = true;
                $this->mainAliased[$src->name] = true;
                $this->refCellSrc[$src->name] = true;
                $this->refCellLit[$src->name] = true;
            } elseif (!($src instanceof ArrayAccess_) && !($src instanceof StaticProp_) && !($src instanceof \Compile\Mir\PropertyAccess_)) {
                $this->refuse('ref_cell of ' . $src->kind);
            }
        } elseif ($n instanceof \Compile\Mir\Block) {
            foreach ($n->stmts as $s) {
                // VivifyRefArgs' `holds`: a local a callee keeps lives in a box for the whole frame (the statement is
                // otherwise a no-op natively)
                if ($s instanceof RefCell_ && !($s->refSource instanceof LoadLocal)) {
                    $this->refuse('ref_cell statement of ' . $s->refSource->kind);
                }
            }
        } elseif ($n instanceof Closure_) {
            foreach ($n->captureByRef as $i => $br) {
                $c = $n->captures[$i] ?? null;
                if (!$br) {
                    continue;
                }
                if (!($c instanceof LoadLocal)) {
                    $this->refuse('by-ref closure capture of ' . ($c === null ? '?' : $c->kind));
                }
                // the literal stores the box the local lives in (a frame box, its module cell)
                $this->addressed[$c->name] = true;
                $this->mainAliased[$c->name] = true;
                $this->refCellSrc[$c->name] = true;
            }
        } elseif ($n instanceof Foreach_ && $n->byRef && $n->iterClass === 'Generator') {
            if (!$n->bindRef) {
                $this->genBound($n->valueVar);
            }
        } elseif ($n instanceof Foreach_ && $n->byRef && $n->bindRef) {
            // bound per element: the body's `$v = &$a[$k]` (LowerFromAst::bindRefTakenForeachVars) does the binding
        } elseif ($n instanceof Foreach_ && $n->byRef) {
            if (!ForeachRefScope::scoped($n, $this->fd)) {
                $this->refuse('by-ref foreach over ' . $n->array->kind . ' whose elements stay references after the loop, not bound per element');
            }
            $this->scoped[\spl_object_id($n)] = true;
            $this->scopedVar[$n->valueVar] = true;
            $this->addressed[$n->valueVar] = true;
            $this->nonBox[$n->valueVar] = true;
            $this->binding[$n->valueVar] ??= $n->array->type->kind === Type::KIND_CELL ? Type::cell() : ($n->array->type->element ?? Type::unknown());
        } elseif ($n instanceof Unset_) {
            foreach ($n->targets as $t) {
                if ($t instanceof LoadLocal) {
                    $this->owning[$t->name] = true;
                }
            }
        } elseif ($n instanceof StoreLocal) {
            if ($n->type->kind !== Type::KIND_NULL) {
                $this->binding[$n->name] ??= $n->type;
            }
        } elseif ($n instanceof Call && ($fn = $this->callee($n->function)) !== null) {
            $this->byRefArgs($fn, 0, $n->args, $byRefArgs);
        } elseif ($n instanceof MethodCall_ || $n instanceof StaticCall_ || $n instanceof NewObj) {
            // (the site in a local of its own: a dynamic call's argument a target might take by reference is then that local, not `$n`)
            $site = $n;
            foreach (($this->targets)($site) as $tfd) {
                $this->byRefArgs($tfd, \count($tfd->params) > 0 && $tfd->params[0]->name === 'this' ? 1 : 0, $n->args, $byRefArgs);
            }
        }
        foreach ($n->children() as $c) {
            $this->scan($c, $byRefArgs);
        }
    }

    /**
     * The locals `$fd`'s by-ref parameters take the address of (`$skip`: a leading `$this`).
     * @param Node[] $args
     * @param array<string, bool> $byRefArgs
     */
    private function byRefArgs(FunctionDef $fd, int $skip, array $args, array &$byRefArgs): void
    {
        foreach ($args as $i => $a) {
            $p = $fd->params[$i + $skip] ?? null;
            if ($p === null || !$p->byRef) {
                continue;
            }
            $root = $a;
            while ($root instanceof ArrayAccess_) {
                $root = $root->array;
            }
            if (self::keeps($fd, $p)) {
                // the callee keeps the address: a local goes into a box for its whole frame (an element: `a_ref_box`)
                if ($root instanceof LoadLocal && $root === $a) {
                    $this->addressed[$root->name] = true;
                    $this->mainAliased[$root->name] = true;
                    if (isset(Lower::$cellArrayRef[$fd->name . ':' . $p->name])) {
                        // a cell natively, whatever class the local has: the box they share holds one
                        $this->refCellLit[$root->name] = true;
                    }
                }
                continue;
            }
            if ($root instanceof LoadLocal) {
                $byRefArgs[$root->name] = true;
            }
        }
    }
}
