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
    /** @var array<string, bool> locals a `RefCell_` takes a reference to (`[&$x]`, `$a[] = &$x`): their binding must be a box */
    public array $refCellSrc = [];

    /**
     * @param array<string, FunctionDef> $callees
     * @param \Closure(Node): FunctionDef[] $targets the bodies a method / static / constructor call can reach
     */
    public function __construct(private FunctionDef $fd, private array $callees, private \Closure $targets)
    {
        foreach ($fd->params as $p) {
            if ($p->refPack) {
                $this->refuse('by-ref variadic $' . $p->name . ' (needs REF cells, step 9)');
            }
            if ($p->byRef) {
                if ($p->refKept) {
                    $this->refuse('by-ref param $' . $p->name . ' its body keeps (needs REF cells, step 7)');
                }
                $this->addressed[$p->name] = true;
                $this->byRefParam[$p->name] = true;
                $this->nonBox[$p->name] = true;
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

    public function isA(string $name): bool
    {
        return isset($this->addressed[$name]);
    }

    private function refuse(string $what): never
    {
        throw new \RuntimeException('native: ' . $this->fd->name . ': unsupported reference: ' . $what);
    }

    /** @param array<string, bool> $byRefArgs */
    private function scan(Node $n, array &$byRefArgs): void
    {
        if ($n instanceof StaticLocalDecl_) {
            $this->addressed[$n->name] = true;
            $this->cell[$n->name] = $n->cell;
            if ($n->guard !== '') {
                $this->guard[$n->name] = $n->guard;
            }
            $this->binding[$n->name] ??= $n->type;
        } elseif ($n instanceof RefAlias_) {
            $this->addressed[$n->target] = true;
            $this->addressed[$n->source] = true;
            $this->owning[$n->target] = true;
            $this->aliases[] = [$n->target, $n->source];
            $this->mainAliased[$n->target] = true;
            $this->mainAliased[$n->source] = true;
        } elseif ($n instanceof RefBind_) {
            $fds = $n->call instanceof Call ? (isset($this->callees[$n->call->function]) ? [$this->callees[$n->call->function]] : [])
                : ($this->targets)($n->call);
            $ok = $fds !== [];
            foreach ($fds as $tfd) {
                $ok = $ok && $tfd->returnsByRef;
            }
            if (!$ok) {
                $this->refuse('$' . $n->target . ' = &' . $n->call->kind . ' (needs a by-ref function call)');
            }
            $this->addressed[$n->target] = true;
            $this->owning[$n->target] = true;
            $this->binding[$n->target] ??= $n->call->type;
        } elseif ($n instanceof RefAddr_) {
            if (!($n->lvalue instanceof StaticProp_) && !($n->lvalue instanceof ArrayAccess_)) {
                $this->refuse('$' . $n->target . ' = &' . $n->lvalue->kind . ' (property reference: M6.8)');
            }
            $this->addressed[$n->target] = true;
            $this->owning[$n->target] = true;
            $this->mainAliased[$n->target] = true;
            $this->binding[$n->target] ??= $n->lvalue->type;
        } elseif ($n instanceof RefCell_) {
            $src = $n->refSource;
            if ($src instanceof LoadLocal) {
                // the REF cell shares the local's box: the local lives in one (a frame box, or its module cell)
                $this->addressed[$src->name] = true;
                $this->mainAliased[$src->name] = true;
                $this->refCellSrc[$src->name] = true;
            } elseif (!($src instanceof ArrayAccess_) && !($src instanceof StaticProp_)) {
                $this->refuse('ref_cell of ' . $src->kind . ' (property reference: M6.8)');
            }
        } elseif ($n instanceof \Compile\Mir\Block) {
            foreach ($n->stmts as $s) {
                if ($s instanceof RefCell_) {
                    $this->refuse('ref_cell statement of ' . $s->refSource->kind . ' (a local a callee keeps: M6.7)');
                }
            }
        } elseif ($n instanceof Closure_) {
            foreach ($n->captureByRef as $br) {
                if ($br) {
                    $this->refuse('by-ref closure capture (closures, step 9)');
                }
            }
        } elseif ($n instanceof Foreach_ && $n->byRef) {
            if ($n->bindRef || !ForeachRefScope::scoped($n, $this->fd)) {
                $this->refuse('by-ref foreach over ' . $n->array->kind . ' whose elements stay references after the loop (bound per element: needs REF cells, step 7)');
            }
            $this->scoped[\spl_object_id($n)] = true;
            $this->scopedVar[$n->valueVar] = true;
            $this->addressed[$n->valueVar] = true;
            $this->nonBox[$n->valueVar] = true;
            $this->binding[$n->valueVar] ??= $n->array->type->element ?? Type::unknown();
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
        } elseif ($n instanceof Call && isset($this->callees[$n->function])) {
            $this->byRefArgs($this->callees[$n->function], 0, $n->args, $byRefArgs);
        } elseif ($n instanceof MethodCall_ || $n instanceof StaticCall_ || $n instanceof NewObj) {
            foreach (($this->targets)($n) as $tfd) {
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
            if ($p->refKept) {
                $this->refuse('argument ' . (string)$i . ' of ' . $fd->name . ': its callee keeps the reference (needs REF cells, step 7)');
            }
            $root = $a;
            while ($root instanceof ArrayAccess_) {
                $root = $root->array;
            }
            if ($root instanceof LoadLocal) {
                $byRefArgs[$root->name] = true;
            }
        }
    }
}
