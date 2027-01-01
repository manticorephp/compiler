<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\Call;
use Compile\Mir\Foreach_;
use Compile\Mir\FunctionDef;
use Compile\Mir\IntConst;
use Compile\Mir\LoadLocal;
use Compile\Mir\Node;
use Compile\Mir\Return_;
use Compile\Mir\Type;
use Compile\Mir\Yield_;

/**
 * Generators (M8b, docs/design/native/generators.md): a heap frame and a resume function per generator.
 *
 * A generator function lowers to two LIR functions. The creator, under the function's own symbol and calling
 * convention, allocates a pooled object of class `Generator` (descriptor `nrt_cd_gen_<resume>`, one per generator
 * function: its size and drop fn) and stores the parameters into frame words (a +1 each: the frame outlives the
 * call). The resume function `<fn>$gen(gen)` is the body, lowered by the ordinary `Lower` with each `yield` as a
 * suspend point: the yield stores current / key / state and returns, its resume block is entered from a dispatch
 * on the state word at the top. Which values cross a suspend is read off the finished LIR (liveness over vregs,
 * {@see genSuspend}): exactly those are stored to frame words before the yield's `ret` and loaded at its resume
 * block. php's protocol (current / send / throw / rewind, the Errors) is prelude/native/generators.php over the
 * {@see GEN_NAT} builtins. An exception raised at a yield (`throw()`, or the destroy marker {@see KILL} that no
 * catch takes and every finally runs for) goes through the yield's pad like any raise.
 */
trait LowerGenerators
{
    /** @var array<string, bool> native builtins of prelude/native/generators.php */
    public const GEN_NAT = ['__nat_gen_w' => true, '__nat_gen_sw' => true, '__nat_gen_c' => true, '__nat_gen_sc' => true,
        '__nat_gen_sexc' => true, '__nat_gen_run' => true, '__nat_gen_own' => true, '__nat_gen_retb' => true];

    /** Words after the object header (prelude/native/generators.php). */
    private const G_FN = 0;
    private const G_STATE = 1;
    private const G_FLAGS = 2;
    private const G_CUR = 3;
    private const G_KEY = 4;
    private const G_AUTO = 5;
    private const G_SENT = 6;
    private const G_RET = 7;
    private const G_EXC = 8;
    private const G_FRAME = 9;
    private const F_RUNNING = 1;
    private const F_RETURNED = 4;
    /** A by-ref generator (`function &gen()`): its current is a REF cell of the yielded variable's box. */
    private const F_BYREF = 8;
    /** The destroy marker: a static object of a class id no class has, raised at the yield a dropped generator is suspended at. */
    private const KILL = 'nrt_gen_kill';

    /** 0 outside a generator, 1 while its resume body is lowered, 2 while its creator is. */
    private int $genPhase = 0;
    /** The resume body's generator object (its param), -1 elsewhere. */
    private int $genG = -1;
    /** @var int[] resume block id of each suspend point, state k at index k (0: the start of the body) */
    private array $genResume = [];
    /** @var array<int, int> block id ending in a yield's return → its state k */
    private array $genSuspendOf = [];
    /** @var array<string, int> parameter name → its vreg, in the resume body */
    private array $genParamV = [];
    /** @var array<string, int> parameter name → frame word, of the generator just lowered */
    private array $genParamWord = [];
    /** Frame words of the generator just lowered. */
    private int $genWords = 0;
    /** @var int[] iterators of the enclosing `foreach (gen() as $k => &$v)` loops bound per element ({@see genBindRef}) */
    private array $genRefIter = [];
    /** @var LirFunc[] resume bodies of the program */
    public array $genResumes = [];
    /** @var array<string, array{0: int, 1: array<int, string>}> resume symbol → [object size, pin word → its release] */
    private array $genDescs = [];

    private static function gw(int $i): int
    {
        return MemoryAbi::OBJECT_HEADER_SIZE + 8 * $i;
    }

    // ── the reachable walk ────────────────────────────────────────────

    /**
     * A generator function in the reachable walk: refused shapes, and the Generator methods its objects reach through
     * cells and iterator dispatch.
     * @return string[]
     */
    private static function genWalk(FunctionDef $fd, ClassTable $ct, bool $collect): array
    {
        if (!$collect) {
            if (!$ct->has('Generator')) {
                throw new \RuntimeException('native: ' . $fd->name . ': unsupported generator (class Generator not loaded)');
            }
        }
        $late = self::lateCallees('Generator', $ct);
        self::$newClasses['Generator'] = true;
        return \array_merge($late, self::genMethods($ct));
    }

    /** @return string[] the Generator methods iterator dispatch may call */
    private static function genMethods(ClassTable $ct): array
    {
        /** @var string[] $out */
        $out = [];
        if ($ct->has('Generator')) {
            foreach (['current', 'key', 'next', 'valid', 'rewind', '__nat_fe', '__nat_fe_ref', '__nat_yf'] as $m) {
                $out[] = $ct->methodFn('Generator', $m);
            }
        }
        return $out;
    }

    /**
     * `foreach` over a Generator: the front end leaves it no iterator class; natively it is the Iterator protocol of
     * class Generator, its value read at the generator's element type.
     * @return string[]
     */
    private static function genForeach(Foreach_ $fe, ClassTable $ct): array
    {
        if ($fe->iterClass === '' && $ct->has('Generator')) {
            $fe->iterClass = 'Generator';
            $el = $fe->array->type->element;
            $k = $el === null ? '' : self::kind($el);
            $fe->iterValueType = $el !== null && $k !== '' && self::enumOf($el) === null ? $el : Type::cell();
        }
        return self::genMethods($ct);
    }

    /**
     * `yield from $src` normalises `$src` with the prelude's `__mc_yf_gen`; a source known to be a generator is that
     * generator (+1), an array walks in prelude/native's `__nat_yf_arr` (neither reaches the SPL walk of an erased
     * source, `__mc_yf_wrap`).
     */
    private static function genYieldFrom(Call $n): void
    {
        $t = $n->args[0]->type ?? null;
        if ($t !== null && $t->isGenerator()) {
            $n->function = '__nat_gen_own';
        } elseif ($t !== null && $t->kind === Type::KIND_ARRAY) {
            $n->function = '__nat_yf_arr';
        }
    }

    /**
     * The end of a foreach over an object call result the front end named (`$__fe_subj_N = f(); foreach
     * ($__fe_subj_N …)`): php frees the subject here (a generator's finally bodies run, a destructor runs), not
     * at the end of the scope; the plan's later drop meets null.
     */
    private function feSubjectFree(Foreach_ $fe): void
    {
        $a = $fe->array;
        if (!($a instanceof LoadLocal) || !\str_starts_with($a->name, \Compile\Mir\Passes\LowerFromAst::FE_SUBJ_PREFIX)
            || !isset($this->ownLocals[$a->name]) || ($this->localKind[$a->name] ?? '') !== 'o' || $this->isRef($a->name)) {
            return;
        }
        $l = $this->local($a->name);
        $this->objRelease($l);
        $this->emit(new LirOp('const', $l, [], 0));
    }

    /**
     * php's foreach over a generator holds an iterator object for the loop (zend_generator_get_iterator), which takes
     * an object handle: a bare Generator-class object stands in for it, so `#N` / spl_object_id agree. -1 elsewhere.
     */
    private function genIterHandle(Foreach_ $fe): int
    {
        if ($fe->iterClass !== 'Generator' || (self::genRewind($fe) !== '__nat_fe' && self::genRewind($fe) !== '__nat_fe_ref')) {
            return -1;
        }
        $size = MemoryAbi::OBJECT_HEADER_SIZE;
        $new = ObjectRuntime::newSym($size);
        // (a program may iterate a generator it never creates: a reached prelude helper taking one)
        $this->usedClasses['Generator'] = true;
        $desc = $this->adrSym($this->ct->descSym('Generator'));
        $h = $this->call($new, $new === ObjectRuntime::NEW ? [$this->kInt($size), $desc] : [$desc], 'i');
        $this->pushTmp($h, 'o');
        $this->iterObjOwned[] = $h;
        return $h;
    }

    /**
     * The value of `yield from $gen` (the desugar's `[$__yf_gN = …; foreach …; $__yf_gN->getReturn()]`): the plan
     * reads the block as a borrow, so it is the inner generator's return word borrowed (the generator outlives every
     * read of it in the frame), not getReturn()'s +1.
     */
    private static function genYieldFromValue(\Compile\Mir\Block $b): void
    {
        if (\count($b->stmts) < 3) {
            return;
        }
        $n = \count($b->stmts);
        $s0 = $b->stmts[$n - 3];
        $s2 = $b->stmts[$n - 1];
        if ($s0 instanceof \Compile\Mir\StoreLocal && \str_starts_with($s0->name, '__yf_g') && $b->stmts[$n - 2] instanceof Foreach_
            && $s2 instanceof \Compile\Mir\MethodCall_ && $s2->method === 'getReturn' && $s2->object instanceof LoadLocal
            && $s2->object->name === $s0->name) {
            $c = new Call('__nat_gen_retb', [$s2->object], Type::cell());
            $c->line = $s2->line;
            $b->stmts[$n - 1] = $c;
        }
    }

    /**
     * `$r = yield from $gen;` as a statement: the delegation runs first, then `$r` takes the borrowed return word (a
     * call value: the store does not co-own it, as the plan's borrow says).
     */
    private static function genYieldFromStores(\Compile\Mir\Block $b): void
    {
        /** @var Node[] $out */
        $out = [];
        $changed = false;
        foreach ($b->stmts as $s) {
            $v = $s instanceof \Compile\Mir\StoreLocal ? $s->value : null;
            if ($v instanceof \Compile\Mir\Block) {
                self::genYieldFromValue($v);
                $last = $v->stmts[\count($v->stmts) - 1] ?? null;
                if ($last instanceof Call && $last->function === '__nat_gen_retb') {
                    foreach (\array_slice($v->stmts, 0, -1) as $p) {
                        $out[] = $p;
                    }
                    $s->value = $last;
                    $changed = true;
                }
            }
            $out[] = $s;
        }
        if ($changed) {
            $b->stmts = $out;
        }
    }

    /**
     * The drop of a `yield from` loop variable (`$__yf_kN` / `$__yf_vN`, owned cells) where the plan has none: a
     * `yield from` in an expression (`$r = yield from …`) is a block the flow does not walk as statements, so its loop
     * neither drops the previous binding nor names the variables live at its yield (the LLVM path leaks them alike).
     */
    private function genYfDrop(?string $name): ?\Compile\Mir\MemoryOp_
    {
        if ($name === null || !(\str_starts_with($name, '__yf_k') || \str_starts_with($name, '__yf_v')) || !isset($this->ownLocals[$name])
            || ($this->localKind[$name] ?? '') !== 'c') {
            return null;
        }
        return new \Compile\Mir\MemoryOp_('drop', 'cell', new LoadLocal($name, Type::cell()), Type::void());
    }

    /** The first protocol call of an object foreach: php's get_iterator + rewind over a generator, `yield from`'s own entry. */
    private static function genRewind(Foreach_ $fe): string
    {
        if ($fe->iterClass !== 'Generator') {
            return 'rewind';
        }
        if ($fe->byRef) {
            return '__nat_fe_ref';
        }
        return \str_starts_with($fe->valueVar, '__yf_v') ? '__nat_yf' : '__nat_fe';
    }

    /**
     * A Generator method's cell result (+1) where the front end typed the call at the generator's element or return
     * type (`current()` / `send()` / `getReturn()` : `obj<P>`): unboxed to that class.
     */
    private function genResult(string $fn, \Compile\Mir\MethodCall_ $n, int $d): int
    {
        $k = self::kind($n->type);
        $fd = $this->callees[$fn] ?? null;
        if ($fd === null || !\str_starts_with($fn, 'Generator__') || $k === 'c' || $k === '' || self::kind($fd->returnType) !== 'c'
            || self::enumOf($n->type) !== null) {
            return $d;
        }
        return $this->genUnbox($d, $k);
    }

    /** `current()`'s cell (+1) into a loop variable of class `$vk` (the generator's element class). */
    private function genUnbox(int $c, string $vk): int
    {
        if ($vk === 'i' || $vk === 'f') {
            $r = $this->call($vk === 'f' ? CellRuntime::TO_FLOAT : CellRuntime::TO_INT, [$c], $vk);
            $this->cellDrop($c);
            return $r;
        }
        if ($vk === 's' || $vk === 'a' || $vk === 'o') {
            return $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        }
        $this->reject('generator foreach variable of class ' . $vk, '');
    }

    // ── functions ─────────────────────────────────────────────────────

    /** A generator function: its resume body (kept for {@see lateFunctions}), then its creator, returned. */
    private function genLower(FunctionDef $fd): LirFunc
    {
        $this->genPhase = 1;
        $this->genResume = [];
        $this->genSuspendOf = [];
        $this->genParamV = [];
        $this->genParamWord = [];
        try {
            $resume = $this->lowerFunction($fd);
        } finally {
            $this->genPhase = 0;
            $this->genG = -1;
        }
        $this->genResumes[] = $resume;
        $this->genPhase = 2;
        try {
            $creator = $this->lowerFunction($fd);
        } finally {
            $this->genPhase = 0;
        }
        return $creator;
    }

    /**
     * The resume body's prologue in place of the params: the generator object, and a local per parameter (a closure's
     * captures first) that the start of the body loads from its frame word. Returns the params it took (all).
     * @param ?Type[] $caps
     */
    private function genParams(FunctionDef $fd, ?array $caps): int
    {
        $this->genG = $this->f->newVreg();
        $this->emit(new LirOp('param', $this->genG, [], 0));
        foreach ($fd->params as $i => $p) {
            $k = $caps !== null && $i < \count($caps) ? self::kind($caps[$i]) : self::kind($p->type);
            if ($k === '' || ($p->variadic && $k !== 'a')) {
                $this->reject('param $' . $p->name, $p->type->toString());
            }
            $this->localKind[$p->name] = $k;
            $this->paramNames[$p->name] = true;
            if ($p->byRef) {
                // a kept by-ref param (a by-ref capture too): the frame word is the box the creator took a count on
                $a = $this->f->newVreg();
                $this->refAddr[$p->name] = $a;
                $this->genParamV[$p->name] = $a;
                if ($caps !== null && $i < \count($caps)) {
                    $this->rp->binding[$p->name] = $caps[$i];
                    self::retypeLoads($fd->body, $p->name, $caps[$i]);
                }
                continue;
            }
            if ($this->isRef($p->name)) {
                // a by-value param a reference is taken to (a dynamic call some target of which keeps it): its frame word is
                // loaded into a temp, boxed at the start of the body as a plain function's param is ({@see paramBox})
                $tmp = '__pa' . (string)$this->biTmp++;
                $this->localKind[$tmp] = $k;
                $this->paramBoxes[$p->name] = [$tmp, $caps !== null && $i < \count($caps) ? $caps[$i] : $p->type];
                $this->genParamV[$p->name] = $this->local($tmp);
                continue;
            }
            $this->genParamV[$p->name] = $this->local($p->name);
        }
        return \count($fd->params);
    }

    /** The start of the body (state 0): a generator destroyed before it ran gives back the parameters it owns. */
    private function genStartCheck(): void
    {
        $this->genResume = [$this->f->blocks[1]->id];
        $this->genInject($this->fd->ownGenParams);
    }

    /**
     * At a resume point: the exception `throw()` stored (or the destroy marker) is raised here, through the pad of
     * the locals `$live` the plan owns while suspended.
     * @param array<string, \Compile\Mir\MemoryOp_> $live
     */
    private function genInject(array $live): void
    {
        $x = $this->ldw($this->genG, self::gw(self::G_EXC));
        $inj = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$x], 0, true, '', 'ne', $inj->id, $go->id));
        $saved = $this->enterCold($inj);
        $this->emit(new LirOp('st', -1, [$this->kInt(0), $this->genG], self::gw(self::G_EXC)));
        $this->emit(new LirOp('setexc', -1, [$x]));
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $this->pad($live)));
        $this->cur = $saved;
        $this->start($go);
    }

    /**
     * The creator: a pooled Generator object of this function's descriptor, header words initialised, each parameter
     * (taken by the prologue) stored into its frame word with a +1. A parameter the plan does not own
     * ({@see FunctionDef::$ownGenParams}) is pinned: its +1 goes back in the drop fn.
     */
    private function genCreate(FunctionDef $fd): void
    {
        $resume = self::symbol($fd->name . '$gen');
        $this->usedClasses['Generator'] = true;
        /** @var array<int, string> $pins */
        $pins = [];
        /** @var array<int, array{0: int, 1: int, 2: string}> $stores */
        $stores = [];
        $next = self::G_FRAME + $this->genWords;
        foreach ($fd->params as $p) {
            // a by-value param a reference is taken to arrived in its temp ({@see paramBox} boxes it in the body)
            $at = isset($this->paramBoxes[$p->name]) ? $this->paramBoxes[$p->name][0] : $p->name;
            $k = $this->localKind[$at] ?? '';
            $v = ($p->byRef ? $this->refAddr[$p->name] ?? -1 : $this->locals[$at] ?? -1);
            if ($v < 0 || !isset($this->genParamWord[$p->name])) {
                $this->reject('generator parameter $' . $p->name, $p->type->toString());
            }
            if ($p->byRef) {
                // the caller's box (RefPlan::keeps): the frame holds a count on it, given back by the drop fn
                $rel = $this->boxRelFor($this->rp->binding[$p->name] ?? $p->type, $k);
                if ($rel === null) {
                    $this->reject('by-ref generator parameter $' . $p->name, $p->type->toString());
                }
                $this->call(RefRuntime::RETAIN, [$v], '');
                $stores[] = [$v, self::G_FRAME + $this->genParamWord[$p->name], 'i'];
                $pins[$next] = $rel;
                $stores[] = [$v, $next++, 'i'];
                continue;
            }
            $stores[] = [$v, self::G_FRAME + $this->genParamWord[$p->name], $k];
            if ($k === 's' || $k === 'a' || $k === 'c' || ($k === 'o' && self::enumOf($p->type) === null)) {
                $this->genRetain($k, $v);
                if (!isset($fd->ownGenParams[$p->name])) {
                    // the body borrows it: the drop fn gives the +1 back
                    $pins[$next] = match ($k) { 's' => Runtime::RELEASE, 'a' => ArrayRuntime::RELEASE, 'c' => CellRuntime::DROP, default => ObjectRuntime::RELEASE };
                    $stores[] = [$v, $next++, $k];
                }
            }
        }
        $size = self::gw($next);
        $new = ObjectRuntime::newSym($size);
        $desc = $this->adrSym('nrt_cd_gen_' . $resume);
        $g = $this->call($new, $new === ObjectRuntime::NEW ? [$this->kInt($size), $desc] : [$desc], 'i');
        $this->genDescs[$resume] = [$size, $pins];
        $null = $this->kInt(MemoryAbi::CELL_NULL);
        $zero = $this->kInt(0);
        $this->emit(new LirOp('st', -1, [$this->adrSym($resume), $g], self::gw(self::G_FN)));
        foreach ([self::G_STATE, self::G_EXC] as $i) {
            $this->emit(new LirOp('st', -1, [$zero, $g], self::gw($i)));
        }
        $this->emit(new LirOp('st', -1, [$fd->yieldsByRef ? $this->kInt(self::F_BYREF) : $zero, $g], self::gw(self::G_FLAGS)));
        foreach ([self::G_CUR, self::G_KEY, self::G_SENT, self::G_RET] as $i) {
            $this->emit(new LirOp('st', -1, [$null, $g], self::gw($i)));
        }
        $this->emit(new LirOp('st', -1, [$this->kInt(-1), $g], self::gw(self::G_AUTO)));
        foreach ($stores as [$v, $w, $k]) {
            $this->emit(new LirOp($k === 'f' ? 'stf' : 'st', -1, [$v, $g], self::gw($w)));
        }
        $this->emit(new LirOp('ret', -1, [$g]));
        $this->emitPads();
    }

    private function genRetain(string $k, int $v): void
    {
        if ($k === 's') {
            $this->call(Runtime::RETAIN, [$v], '');
        } elseif ($k === 'a') {
            $this->call(ArrayRuntime::RETAIN, [$v], '');
        } elseif ($k === 'o') {
            $this->call(ObjectRuntime::RETAIN, [$v], '');
        } elseif ($k === 'c') {
            $this->cellRetain($v);
        }
    }

    /**
     * Descriptors and drop fns of the generator functions: a dropped generator that has not finished is resumed with
     * the destroy marker pending (its finally bodies run, the pads drop its locals); then the header cells, the
     * pinned parameters, the injected exception go.
     * @return LirFunc[]
     */
    private function genDropFunctions(): array
    {
        /** @var LirFunc[] $out */
        $out = [];
        if ($this->genDescs === []) {
            return $out;
        }
        $cid = $this->ct->classId('Generator');
        $this->genKillData();
        foreach ($this->genDescs as $resume => [$size, $pins]) {
            $drop = 'nrt_drop_gen_' . $resume;
            $b = new LirBuilder($drop);
            $p = $b->param();
            $st = $b->ld($p, self::gw(self::G_STATE));
            $fl = $b->ld($p, self::gw(self::G_FLAGS));
            $run = $b->block();
            $chk = $b->block();
            $done = $b->block();
            $b->cbr('lt', $st, 0, true, $done, $chk);
            $b->at($chk);
            $busy = $b->f->newVreg();
            $b->emit(new LirOp('andi', $busy, [$fl], self::F_RUNNING));
            $b->cbr('ne', $busy, 0, true, $done, $run);
            $b->at($run);
            $b->st($b->op('orr', $fl, $b->k(self::F_RUNNING)), $p, self::gw(self::G_FLAGS));
            $b->st($b->adr(self::KILL, 8), $p, self::gw(self::G_EXC));
            $b->call($resume, [$p], false);
            $land = $b->block();
            $b->chkexc($land, $done);
            $b->at($land);
            $x = $b->takeexc();
            $real = $b->block();
            $b->cbr('eq', $x, $b->adr(self::KILL, 8), false, $done, $real);
            $b->at($real);
            // ponytail: an exception a finally body throws while the generator is destroyed is dropped (php raises it
            // where the last reference went); the release paths are nothrow
            $b->call(ObjectRuntime::RELEASE, [$x], false);
            $b->br($done);
            $b->at($done);
            foreach ([self::G_CUR, self::G_KEY, self::G_SENT, self::G_RET] as $w) {
                $b->call(CellRuntime::DROP, [$b->ld($p, self::gw($w))], false);
            }
            $e = $b->ld($p, self::gw(self::G_EXC));
            $rel = $b->block();
            $end = $b->block();
            $skip = $b->block();
            $b->cbr('eq', $e, 0, true, $end, $skip);
            $b->at($skip);
            $b->cbr('eq', $e, $b->adr(self::KILL, 8), false, $end, $rel);
            $b->at($rel);
            $b->call(ObjectRuntime::RELEASE, [$e], false);
            $b->br($end);
            $b->at($end);
            foreach ($pins as $w => $rel) {
                $b->call($rel, [$b->ld($p, self::gw($w))], false);
            }
            $b->ret();
            $out[] = $b->f;
            $sym = 'nrt_cd_gen_' . $resume;
            $this->ptrData[$sym] = \pack('P', $cid) . \str_repeat("\0", ClassTable::descriptorSize() - 8)
                . \pack('P', ObjectRuntime::poolClass($size)) . \pack('P', 0) . \pack('P', 0) . \pack('P', 0) . \pack('P', 0);
            $this->relocs[$sym] = [MemoryAbi::DESCRIPTOR_DROP_FN_OFFSET => $drop];
        }
        return $out;
    }

    /** The destroy marker {@see KILL}: never released (its count is huge), class id past the exit marker's. */
    private function genKillData(): void
    {
        if (isset($this->rwData[self::KILL])) {
            return;
        }
        $this->ptrData['nrt_gen_kill_desc'] = \pack('P', $this->ct->closureId + 2) . \str_repeat("\0", ClassTable::descriptorSize() - 8 + 40);
        // the live tag word first (NBE_CHECK reads it before every release), the object at +8
        $this->rwData[self::KILL] = \pack('P', MemoryAbi::RC_TAG_MAGIC) . \pack('P', 0) . \pack('P', 1 << 30) . \pack('P', 0);
        $this->relocs[self::KILL] = [8 + MemoryAbi::OBJECT_DESCRIPTOR_OFFSET => 'nrt_gen_kill_desc'];
    }

    /** The destroy marker object's address. */
    private function genKillAdr(): int
    {
        $this->genKillData();
        $d = $this->f->newVreg();
        $this->emit(new LirOp('adr', $d, [], 8, false, self::KILL));
        return $d;
    }

    // ── the body ──────────────────────────────────────────────────────

    /** A catch in a resume body (in a fiber program: any catch, LowerFibers) lets the destroy marker pass (a finally still runs for it). */
    private function genPass(int $exc, int $pad): void
    {
        if ($this->genPhase !== 1 && !$this->fiberProgram()) {
            return;
        }
        $this->genKillData();
        $out = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$exc, $this->genKillAdr()], 0, false, '', 'eq', $out->id, $go->id));
        $this->start($out);
        $this->emit(new LirOp('setexc', -1, [$exc]));
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $pad));
        $this->start($go);
    }

    /** A throw out of a finally body run for the destroy marker: nothing to chain under (it goes to `$no`). */
    private function genChainSkip(int $pv, LirBlock $no): void
    {
        if ($this->genPhase !== 1 && !$this->fiberProgram()) {
            return;
        }
        $this->genKillData();
        $go = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$pv, $this->genKillAdr()], 0, false, '', 'eq', $no->id, $go->id));
        $this->start($go);
    }

    /** `$n` as a cell this frame owns (+1): a borrow is retained. */
    private function genOwnedCell(Node $n): int
    {
        if ($n instanceof \Compile\Mir\RefCell_) {
            // a by-ref generator's yield (LowerFromAst::yieldRefs)
            $src = $n->refSource;
            // ponytail: `yield $o['k']` of an ArrayAccess yields offsetGet()'s value, a `&offsetGet` box when it matters
            return $src instanceof \Compile\Mir\ArrayAccess_ && self::kind($src->array->type) === 'o' ? $this->genOwnedCell($src) : $this->refCellExpr($n);
        }
        $t = self::under($n);
        if ($t instanceof \Compile\Mir\Ternary && $t->then !== null) {
            // each arm owned on its own (a conditional result's ownership is the plan's business elsewhere)
            $d = $this->cellMark($this->f->newVreg());
            $yes = $this->f->newBlock();
            $no = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->cond($t->cond, $yes, $no);
            $this->start($yes);
            $this->emit(new LirOp('mov', $d, [$this->genOwnedCell($t->then)]));
            $this->br($join);
            $this->start($no);
            $this->emit(new LirOp('mov', $d, [$this->genOwnedCell($t->else_)]));
            $this->start($join);
            return $d;
        }
        [$c] = $this->boxNode($n);
        $u = self::under($n);
        $k = self::kind($u->type);
        $owned = match ($k) {
            // (an owned conditional, `$o[$k] ?? d`: every arm hands out its own count)
            'c' => $this->cellFresh($u) || $this->own->condOwnedTemp($u),
            's' => $this->freshStr($u),
            'a' => $this->freshArr($u),
            'o' => $this->freshObj($u),
            default => true,
        };
        if (!$owned && !self::isNull($u)) {
            $this->cellRetain($c);
        }
        return $c;
    }

    /**
     * `yield [$k =>] $v`: key and value become the frame's current / key (owned cells, the previous ones dropped), the
     * state word names this suspend point, the body returns. The resume block raises an injected exception, then the
     * expression's value is the sent cell, moved out of the frame (+1; null when nothing was sent).
     */
    private function genYield(Yield_ $y): int
    {
        if ($this->genPhase !== 1 || $y->from) {
            $this->rejectNode($y);
        }
        $g = $this->genG;
        $mark = \count($this->tmpV);
        $held = \count($this->magicHeld);
        $v = $y->value !== null ? $this->genOwnedCell($y->value) : $this->cellConst(MemoryAbi::CELL_NULL);
        $this->pushTmp($v, 'c');
        if ($y->key !== null) {
            $kc = $this->genOwnedCell($y->key);
            if (!($y->key instanceof LoadLocal && \str_starts_with($y->key->name, '__yf_k'))) {
                $this->genAutoKey($kc);
            }
        } else {
            $a = $this->ldw($g, self::gw(self::G_AUTO));
            $a1 = $this->aluK('addi', $a, 1);
            $this->emit(new LirOp('st', -1, [$a1, $g], self::gw(self::G_AUTO)));
            $kc = $this->boxInt($a1);
        }
        $this->truncTmp($mark);
        // value and key own their counts: an offsetGet result held for them goes now (a held slot does not outlive the suspend)
        $this->dropHeldFrom($held);
        $ok = $this->ldw($g, self::gw(self::G_KEY));
        $oc = $this->ldw($g, self::gw(self::G_CUR));
        $this->emit(new LirOp('st', -1, [$kc, $g], self::gw(self::G_KEY)));
        $this->emit(new LirOp('st', -1, [$v, $g], self::gw(self::G_CUR)));
        $this->cellDrop($this->cellMark($ok));
        $this->cellDrop($this->cellMark($oc));
        $this->refSuspend();
        $k = \count($this->genResume);
        $this->emit(new LirOp('st', -1, [$this->kInt($k), $g], self::gw(self::G_STATE)));
        $this->genSuspendOf[$this->cur->id] = $k;
        $this->emit(new LirOp('ret'));
        $r = $this->f->newBlock();
        $this->genResume[] = $r->id;
        $this->start($r);
        $this->refResume();
        $live = $y->ownLive;
        foreach ([$y->key, $y->value] as $kv) {
            $d = $kv instanceof LoadLocal ? $this->genYfDrop($kv->name) : null;
            if ($d !== null && !isset($live[$kv->name])) {
                $live[$kv->name] = $d;
            }
        }
        $this->genInject($live);
        $s = $this->cellMark($this->ldw($g, self::gw(self::G_SENT)));
        $this->emit(new LirOp('st', -1, [$this->kInt(MemoryAbi::CELL_NULL), $g], self::gw(self::G_SENT)));
        return $s;
    }

    /**
     * The box a by-ref foreach binds to the current value of generator `$iter` (+1): the box of its REF cell, or a
     * fresh box of the value (a by-ref generator that yielded a non-variable).
     */
    private function genCurBox(int $iter): int
    {
        $w = $this->ldw($iter, self::gw(self::G_CUR));
        $d = $this->f->newVreg();
        $ref = $this->f->newBlock();
        $val = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->refTest($w, $ref, $val);
        $this->start($ref);
        $b = $this->refBoxOf($w);
        $this->call(RefRuntime::RETAIN, [$b], '');
        $this->emit(new LirOp('mov', $d, [$b]));
        $this->br($join);
        $this->start($val);
        $c = $this->cellMark($w);
        $this->cellRetain($c);
        $this->emit(new LirOp('mov', $d, [$this->call(RefRuntime::NEW, [$c], 'i')]));
        $this->start($join);
        return $d;
    }

    /** `foreach (gen() as &$v)`: `$v` (an owning A name of a cell) binds the current box; the old binding goes. */
    private function genBindRef(string $name, int $iter): void
    {
        $b = $this->genCurBox($iter);
        $this->call($this->boxRel($name), [$this->refOwn[$name]], '');
        $this->emit(new LirOp('mov', $this->refAddr[$name], [$b]));
        $this->emit(new LirOp('mov', $this->refOwn[$name], [$b]));
    }

    /** An explicit integer key above the largest one used becomes it (php's largest_used_integer_key). */
    private function genAutoKey(int $kc): void
    {
        $g = $this->genG;
        $isInt = $this->f->newBlock();
        $up = $this->f->newBlock();
        $join = $this->f->newBlock();
        $t = $this->aluK('asri', $kc, MemoryAbi::CELL_TAG_SHIFT);
        $this->emit(new LirOp('cbr', -1, [$t], self::intHdr(), true, '', 'eq', $isInt->id, $join->id));
        $this->start($isInt);
        $iv = $this->sext48($kc);
        $a = $this->ldw($g, self::gw(self::G_AUTO));
        $this->emit(new LirOp('cbr', -1, [$iv, $a], 0, false, '', 'gt', $up->id, $join->id));
        $this->start($up);
        $this->emit(new LirOp('st', -1, [$iv, $g], self::gw(self::G_AUTO)));
        $this->start($join);
    }

    /**
     * `return [v]` in a generator: the value goes to the frame's return word, the plan's drops and finally bodies run,
     * then the generator is done (returned).
     */
    private function genRet(Return_ $n): void
    {
        $v = $n->value;
        // an owned local the plan moves out by the return: its +1 goes to the return word
        $moved = $n->ownMove && $v instanceof LoadLocal && isset($this->ownLocals[$v->name]) && !$this->isRef($v->name) ? $v->name : '';
        if ($v !== null) {
            $c = $moved !== '' ? $this->boxNode($v)[0] : $this->genOwnedCell($v);
            $old = $this->ldw($this->genG, self::gw(self::G_RET));
            $this->emit(new LirOp('st', -1, [$c, $this->genG], self::gw(self::G_RET)));
            $this->cellDrop($this->cellMark($old));
        }
        $this->releaseIterOwned();
        $this->ownDrops($n, $moved);
        $this->refExit();
        $this->leaveArena();
        $this->genDone();
        $this->emit(new LirOp('ret'));
    }

    /** The body finished: returned, and the frame lets go of its last current / key (php's are null from here). */
    private function genDone(): void
    {
        $saved = $this->stmtLive;
        $this->stmtLive = [];
        $g = $this->genG;
        $fl = $this->ldw($g, self::gw(self::G_FLAGS));
        $this->emit(new LirOp('st', -1, [$this->aluK('orri', $fl, self::F_RETURNED), $g], self::gw(self::G_FLAGS)));
        $ok = $this->ldw($g, self::gw(self::G_KEY));
        $oc = $this->ldw($g, self::gw(self::G_CUR));
        $null = $this->kInt(MemoryAbi::CELL_NULL);
        $this->emit(new LirOp('st', -1, [$null, $g], self::gw(self::G_KEY)));
        $this->emit(new LirOp('st', -1, [$null, $g], self::gw(self::G_CUR)));
        $this->cellDrop($this->cellMark($ok));
        $this->cellDrop($this->cellMark($oc));
        $this->stmtLive = $saved;
    }

    /**
     * The suspend points, once the body is lowered: the entry dispatches on the state word, each resume block loads
     * the values live into it from frame words and its yield stores them (with its state), every other return marks
     * the generator finished, and every return clears the running flag.
     */
    private function genSuspend(): void
    {
        $f = $this->f;
        $g = $this->genG;
        $entry = $f->blocks[0];
        \array_pop($entry->ops);
        $s = $f->newVreg();
        $entry->ops[] = new LirOp('ld', $s, [$g], self::gw(self::G_STATE));
        /** @var LirBlock[] $chain */
        $chain = [];
        $cur = $entry;
        foreach ($this->genResume as $k => $rid) {
            $next = $f->newBlock();
            $chain[] = $next;
            $cur->ops[] = new LirOp('cbr', -1, [$s], $k, true, '', 'eq', $rid, $next->id);
            $cur = $next;
        }
        $cur->ops[] = new LirOp('ret');
        \array_splice($f->blocks, 1, 0, $chain);
        $this->prune();
        // the values the entry block defines are defined on every entry: never stored across a yield, so out of the sets below
        // (in them each is live through every block: blocks x entry constants, quadratic in a long body)
        /** @var array<int, bool> $fixed */
        $fixed = [];
        foreach ($entry->ops as $op) {
            if ($op->dst >= 0) {
                $fixed[$op->dst] = true;
            }
        }
        // liveness over vregs (a block's dst is written, its srcs read; no op reads its dst)
        /** @var array<int, array<int, bool>> $use */
        $use = [];
        /** @var array<int, array<int, bool>> $def */
        $def = [];
        /** @var array<int, int[]> $succ */
        $succ = [];
        foreach ($f->blocks as $b) {
            $u = [];
            $d = [];
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $r) {
                    if (!isset($d[$r]) && !isset($fixed[$r])) {
                        $u[$r] = true;
                    }
                }
                if ($op->dst >= 0) {
                    $d[$op->dst] = true;
                }
            }
            $use[$b->id] = $u;
            $def[$b->id] = $d;
            $succ[$b->id] = $b->successors();
        }
        foreach ($this->genSuspendOf as $bid => $k) {
            // a value live into a resume block is live out of its yield (stored there): the suspend is an edge
            if (isset($succ[$bid])) {
                $succ[$bid] = [$this->genResume[$k]];
            }
        }
        /** @var array<int, array<int, bool>> $in */
        $in = [];
        foreach ($f->blocks as $b) {
            $in[$b->id] = $use[$b->id];
        }
        $n = \count($f->blocks);
        do {
            $changed = false;
            for ($i = $n - 1; $i >= 0; $i--) {
                $id = $f->blocks[$i]->id;
                $nin = $in[$id];
                foreach ($succ[$id] as $sid) {
                    foreach ($in[$sid] as $r => $_) {
                        if (!isset($nin[$r]) && !isset($def[$id][$r])) {
                            $nin[$r] = true;
                        }
                    }
                }
                if (\count($nin) !== \count($in[$id])) {
                    $in[$id] = $nin;
                    $changed = true;
                }
            }
        } while ($changed);
        /** @var array<int, int> $slots address vreg → its frame slot; -1: a copy of one */
        $slots = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'fslot') {
                    $slots[$op->dst] = $op->imm;
                } elseif ($op->op === 'mov' && isset($slots[$op->srcs[0]])) {
                    $slots[$op->dst] = -1;
                }
            }
        }
        /** @var array<int, int> $word vreg → frame word */
        $word = [];
        $nw = 0;
        foreach ($this->genParamV as $name => $v) {
            $word[$v] = self::G_FRAME + $nw;
            $this->genParamWord[$name] = $nw;
            $nw++;
        }
        /** @var array<int, int[]> $liveAt resume block id → the vregs it loads */
        $liveAt = [];
        /** @var array<int, int[]> $slotAt resume block id → the slot addresses it takes again, in the new native frame */
        $slotAt = [];
        foreach ($this->genResume as $rid) {
            if (!isset($in[$rid])) {
                continue;
            }
            $vs = [];
            foreach ($in[$rid] as $r => $_) {
                if (isset($fixed[$r])) {
                    continue;
                }
                if (isset($slots[$r])) {
                    if ($slots[$r] < 0) {
                        $this->reject('copied frame slot address live across a yield', '');
                    }
                    $slotAt[$rid][] = $r;
                    continue;
                }
                if (!isset($word[$r])) {
                    $word[$r] = self::G_FRAME + $nw++;
                }
                $vs[] = $r;
            }
            $liveAt[$rid] = $vs;
        }
        $this->genWords = $nw;
        /** @var array<int, int> $resumeOf suspend block id → the resume block after it */
        $resumeOf = [];
        /** @var array<int, LirBlock> $byId */
        $byId = [];
        foreach ($f->blocks as $b) {
            $byId[$b->id] = $b;
        }
        foreach ($this->genSuspendOf as $bid => $k) {
            $resumeOf[$bid] = $this->genResume[$k];
        }
        foreach ($f->blocks as $b) {
            $last = \count($b->ops) - 1;
            if ($last < 0 || $b->ops[$last]->op !== 'ret') {
                continue;
            }
            // (an element read, not array_pop's answer: a cell stored back erased `LirBlock::$ops` program-wide)
            $ret = $b->ops[$last];
            \array_pop($b->ops);
            if (isset($resumeOf[$b->id])) {
                foreach ($liveAt[$resumeOf[$b->id]] ?? [] as $r) {
                    $b->ops[] = new LirOp(isset($f->fpr[$r]) ? 'stf' : 'st', -1, [$r, $g], self::gw($word[$r]));
                }
            } else {
                // finished: returned, or an exception left the body
                $m1 = $f->newVreg();
                $b->ops[] = new LirOp('const', $m1, [], -1);
                $b->ops[] = new LirOp('st', -1, [$m1, $g], self::gw(self::G_STATE));
            }
            $fl = $f->newVreg();
            $b->ops[] = new LirOp('ld', $fl, [$g], self::gw(self::G_FLAGS));
            $fl2 = $f->newVreg();
            $b->ops[] = new LirOp('andi', $fl2, [$fl], ~self::F_RUNNING);
            $b->ops[] = new LirOp('st', -1, [$fl2, $g], self::gw(self::G_FLAGS));
            $b->ops[] = $ret;
        }
        foreach ($liveAt as $rid => $vs) {
            /** @var LirOp[] $loads */
            $loads = [];
            foreach ($slotAt[$rid] ?? [] as $r) {
                $loads[] = new LirOp('fslot', $r, [], $slots[$r]);
            }
            foreach ($vs as $r) {
                $loads[] = new LirOp(isset($f->fpr[$r]) ? 'ldf' : 'ld', $r, [$g], self::gw($word[$r]));
            }
            foreach ($byId[$rid]->ops as $op) {
                $loads[] = $op;
            }
            $byId[$rid]->ops = $loads;
        }
    }

    // ── builtins ──────────────────────────────────────────────────────

    /** The {@see GEN_NAT} builtins; -1 when `$n` is none. */
    private function genBuiltin(Call $n): int
    {
        $fn = $n->function;
        if (!isset(self::GEN_NAT[$fn])) {
            return -1;
        }
        $a = $n->args;
        $g = $this->expr($a[0]);
        if ($fn === '__nat_gen_retb') {
            return $this->cellMark($this->ldw($g, self::gw(self::G_RET)));
        }
        if ($fn === '__nat_gen_own') {
            if (!$this->freshObj($a[0])) {
                $this->call(ObjectRuntime::RETAIN, [$g], '');
            }
            return $g;
        }
        if ($fn === '__nat_gen_run') {
            /** @var string[] $targets */
            $targets = [];
            foreach ($this->callees as $name => $fd) {
                if ($fd->isGenerator) {
                    $targets[] = self::symbol($name . '$gen');
                }
            }
            // the resume function never changes: a pure load, gone once the call is direct (one generator function)
            $fp = $this->f->newVreg();
            $this->emit(new LirOp('ldh', $fp, [$g], self::gw(self::G_FN)));
            $this->emit(new LirOp('calli', -1, [$fp, $g], 0, false, \implode(',', $targets)));
            $this->checkExc($n->ownLive !== [] ? $n->ownLive : $this->stmtLive);
            return $this->kInt(0);
        }
        if ($fn === '__nat_gen_sexc') {
            $e = $this->expr($a[1]);
            if (!$this->freshObj($a[1])) {
                $this->call(ObjectRuntime::RETAIN, [$e], '');
            }
            $this->emit(new LirOp('st', -1, [$e, $g], self::gw(self::G_EXC)));
            return $this->kInt(0);
        }
        if (!($a[1] instanceof IntConst)) {
            $this->rejectNode($a[1]);
        }
        $off = self::gw($a[1]->value);
        if ($fn === '__nat_gen_w') {
            return $this->ldw($g, $off);
        }
        if ($fn === '__nat_gen_sw') {
            $this->emit(new LirOp('st', -1, [$this->expr($a[2]), $g], $off));
            return $this->kInt(0);
        }
        if ($fn === '__nat_gen_c') {
            // a by-ref generator's current is a REF cell: its value
            $c = $this->cellElemRead($this->ldw($g, $off));
            $this->cellRetain($c);
            return $c;
        }
        // __nat_gen_sc
        $c = $this->genOwnedCell($a[2]);
        $old = $this->ldw($g, $off);
        $this->emit(new LirOp('st', -1, [$c, $g], $off));
        $this->cellDrop($this->cellMark($old));
        return $this->kInt(0);
    }
}
