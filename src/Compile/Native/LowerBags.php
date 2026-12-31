<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\Node;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\StoreProperty;
use Compile\Mir\Type;

/**
 * Dynamic properties: the property bag of `stdClass` and of `#[AllowDynamicProperties]` classes (`ClassDef::$hasBag`).
 * The bag is the LLVM path's: one word at `ClassDef::bagOffset()` holding a cell-hinted, string-keyed array (NULL
 * until the first dynamic store), shared copy-on-write by `clone`, released by the class's drop. Its offset differs
 * between a bag class and its subclasses, so every access goes through {@see BAGSLOT} (class id → the word's address).
 * php warns on an undefined dynamic read and deprecates a dynamic store on a class without a bag; both raise an Error
 * here (Manticore throws where php warns).
 */
trait LowerBags
{
    private const BAGSLOT = 'nrt_bagslot';
    private const BAG_GET = 'nrt_bag_get';
    private const BAG_SET = 'nrt_bag_set';
    private const BAG_UNSET = 'nrt_bag_unset';
    private const TOBAG = 'nrt_tobag';

    /** @var array<int, string> a `$o->$name = $v;` statement (spl_object_id) → the shared helper that lowers it ({@see outlineDynStores}) */
    private static array $dynOut = [];
    /** @var array<string, string> a dynamic-store helper → the function it was cut out of */
    private static array $dynHelpers = [];

    /**
     * A dynamic-name store or unset lowers to an arm per (class, property) of the whole program ({@see dynPropStore}: 60k
     * blocks in symfony-app, per site; a function with fifty of them was 3.4M blocks and 8 GB). Each statement `$o->$n = $v;`
     * and `unset($o->$n);` of a user function is cut out into a helper (`$o, $n[, $v]`) holding the one switch, and the site
     * becomes a call. A helper is a trace hop (no frame of its own) and an internal body for the caller's exceptional edge
     * (an Error it raises names the site's file and line). It is shared PROGRAM-WIDE: its name is a hash of everything that
     * changes the code it lowers to — the statement kind, the receiver / name / value / result / index types, and the scope
     * of the function it was cut out of ({@see dynScope}: the class `fnClass()` reads off the name, closure or not, the
     * bind / rebind / unscoped flags). The helper's own name keeps what the lowering reads off a name (the class prefix, a
     * closure's `__closure_`), so two functions of the same scope and shape call one body. A compiler-synthesized owner
     * keeps a helper of its own. Sites php reads as a value, a reference binding, a rebound `$this` and a prelude / stdlib
     * function keep the inline switch.
     * @param \Compile\Mir\FunctionDef[] $fns
     * @param array<string, mixed> $classes the program's classes by name
     * @return \Compile\Mir\FunctionDef[] `$fns` and the helpers
     */
    public static function outlineDynStores(array $fns, array $classes): array
    {
        self::$dynOut = [];
        self::$dynHelpers = [];
        self::cellShareBegin($classes, $fns);
        $extra = [];
        /** @var array<string, string> $made shape (with the scope) → helper name */
        $made = [];
        /** @var array<string, bool> $perFn the (function, shape) pairs a per-function helper would have been */
        $perFn = [];
        $sites = 0;
        foreach ($fns as $fd) {
            if ($fd->isExtern || (StdlibSource::owns($fd->name) && !\str_starts_with($fd->name, NativeLib::PREFIX))) {
                continue;
            }
            [$scope, $pre] = self::dynScope($fd, $classes);
            if ($fd->isPrelude && $scope === '') {
                // (a compiler-synthesized prelude body, `__mc_unser_set`: no peer to share with, and a helper is bigger than its one inline site)
                continue;
            }
            /** @var Node[] $stack */
            $stack = [$fd->body];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if (!$fd->isPrelude) {
                    self::cellShareScan($n, $fd, $scope, $pre);
                }
                if ($n instanceof \Compile\Mir\Closure_) {
                    continue;
                }
                /** @var list<Node[]> $lists the statement lists of `$n` (a try's body, catches and finally are lists, not Blocks) */
                $lists = [];
                if ($n instanceof \Compile\Mir\Block) {
                    $lists[] = $n->stmts;
                } elseif ($n instanceof \Compile\Mir\TryCatch_) {
                    $lists[] = $n->tryBody;
                    foreach ($n->catches as $mc) {
                        $lists[] = $mc->body;
                    }
                    $lists[] = $n->finallyBody;
                } elseif ($n instanceof \Compile\Mir\Switch_) {
                    foreach ($n->arms as $arm) {
                        $lists[] = $arm->body;
                    }
                }
                // (a library's site is one call of an adapter: nothing to share)
                foreach (NativeLib::$building ? [] : $lists as $list) {
                    foreach ($list as $s) {
                        $unset = $s instanceof \Compile\Mir\Unset_;
                        if ($unset ? !self::dynUnsetEligible($s, $fd) : (!($s instanceof \Compile\Mir\StoreDynProp_) || !self::dynOutEligible($s, $fd))) {
                            continue;
                        }
                        if ($unset) {
                            $d = $s->targets[0];
                            $shape = 'u|' . $d->object->type->toString() . '|' . $d->name->type->toString() . '|' . $s->type->toString();
                            $ref = null;
                            $vn = null;
                        } else {
                            // (a reference binding `$o->$n = &$a[$i]`: the array by reference and the index are the arguments)
                            $ref = $s->value instanceof \Compile\Mir\RefCell_ ? $s->value->refSource : null;
                            // (`$o->$n = null`: no value parameter, the helper stores the literal)
                            $vn = $s->value instanceof \Compile\Mir\NullConst ? null : ($ref instanceof \Compile\Mir\ArrayAccess_ ? $ref->array : ($ref instanceof \Compile\Mir\LoadLocal ? $ref : $s->value));
                            $shape = 's|' . $s->object->type->toString() . '|' . $s->name->type->toString() . '|' . ($vn === null ? 'null' : $vn->type->toString()) . '|' . $s->type->toString()
                                . ($ref instanceof \Compile\Mir\ArrayAccess_ ? '|ref:' . self::dynIndexType($ref->index->type)->toString() . ':' . $ref->type->toString() : ($ref instanceof \Compile\Mir\LoadLocal ? '|reflocal:' . $s->value->type->toString() : ''));
                        }
                        // (a rebound closure's `$this` keeps its name in the helper, which lowers it as the bind's object)
                        $on = !$unset && $s->object instanceof \Compile\Mir\LoadLocal && $s->object->name === 'this' && isset(self::$rebound[$fd->name]) ? 'this' : 'o';
                        $shape .= $on === 'this' ? '|this' : '';
                        $sites++;
                        $perFn[$fd->name . '|' . $shape] = true;
                        $key = ($scope === '' ? $fd->name : $scope) . '|' . $shape;
                        if (!isset($made[$key])) {
                            $h = $pre . '_' . \substr(\md5($key), 0, 12);
                            if ($scope === '') {
                                $h = $fd->name . '__ndyn' . ($unset ? 'u' : '') . (string)\count($made);
                            }
                            $obj = $unset ? $s->targets[0]->object : $s->object;
                            $nm = $unset ? $s->targets[0]->name : $s->name;
                            if ($unset) {
                                $p = [new \Compile\Mir\Param('o', $obj->type), new \Compile\Mir\Param('n', $nm->type)];
                            } else {
                                $p = [new \Compile\Mir\Param($on, $obj->type), new \Compile\Mir\Param('n', $nm->type)];
                                if ($vn !== null) {
                                    $p[] = new \Compile\Mir\Param('v', $vn->type, $ref !== null);
                                }
                                if ($ref instanceof \Compile\Mir\ArrayAccess_) {
                                    $p[] = new \Compile\Mir\Param('x', self::dynIndexType($ref->index->type));
                                }
                            }
                            foreach ($p as $pp) {
                                $pp->nullHinted = true;
                            }
                            if ($ref instanceof \Compile\Mir\LoadLocal) {
                                // (the REF cell shares the local's box: every caller hands the box)
                                $p[2]->refKept = true;
                            }
                            $lo = new \Compile\Mir\LoadLocal($on, $obj->type);
                            $ln = new \Compile\Mir\LoadLocal('n', $nm->type);
                            if ($unset) {
                                $inner = new \Compile\Mir\Unset_([new \Compile\Mir\DynProp_($lo, $ln, $s->targets[0]->type)], $s->type);
                            } else {
                                $inner = new \Compile\Mir\StoreDynProp_($lo, $ln,
                                    $vn === null ? new \Compile\Mir\NullConst($s->value->type) : ($ref instanceof \Compile\Mir\ArrayAccess_ ? new \Compile\Mir\RefCell_(new \Compile\Mir\ArrayAccess_(new \Compile\Mir\LoadLocal('v', $vn->type), new \Compile\Mir\LoadLocal('x', self::dynIndexType($ref->index->type)), $ref->type), $s->value->type)
                                        : ($ref instanceof \Compile\Mir\LoadLocal ? new \Compile\Mir\RefCell_(new \Compile\Mir\LoadLocal('v', $vn->type), $s->value->type) : new \Compile\Mir\LoadLocal('v', $vn->type))), $s->type);
                            }
                            $inner->line = $s->line;
                            $hd = new \Compile\Mir\FunctionDef($h, $p, Type::void(), new \Compile\Mir\Block([$inner], Type::void()));
                            $hd->file = $fd->file;
                            $hd->isPrelude = $fd->isPrelude;
                            $extra[] = $hd;
                            $made[$key] = $h;
                            self::$dynHelpers[$h] = $fd->name;
                            if (isset(self::$bound[$fd->name])) {
                                self::$bound[$h] = self::$bound[$fd->name];
                            }
                            if (isset(self::$rebound[$fd->name])) {
                                self::$rebound[$h] = self::$rebound[$fd->name];
                            }
                            if (isset(self::$unscoped[$fd->name])) {
                                self::$unscoped[$h] = self::$unscoped[$fd->name];
                            }
                        }
                        self::$dynOut[MirFixups::note($s)] = $made[$key];
                    }
                }
                foreach ($n->children() as $c) {
                    if ($c !== null) {
                        $stack[] = $c;
                    }
                }
            }
        }
        \Compile\Stats::line('native dyn helpers: ' . (string)\count($extra) . ' for ' . (string)$sites . ' sites (' . (string)\count($perFn) . ' per-function)');
        return $extra === [] ? $fns : \array_merge($fns, $extra);
    }

    /** A receiver the front end replaced with php's `Using $this when not in object context` throw: nothing after it runs, so no arm per class is lowered for the access. */
    private static function throwsRecv(Node $o): bool
    {
        return $o instanceof \Compile\Mir\Call && $o->function === '__mir_throw_error';
    }

    /** The helper's index parameter for `$o->$n = &$a[$i]`: an int or string key is passed as the cell it is anyway (an int and a cell key are one shape, one body). */
    private static function dynIndexType(Type $t): Type
    {
        return \in_array(self::kind($t), ['i', 's'], true) ? Type::cell() : $t;
    }

    /**
     * What a helper cut out of `$fd` lowers differently by: [the scope key, the helper name's prefix]; key '' = a function
     * that keeps helpers of its own. The lowering reads a function's scope off its NAME ({@see fnClass}: the longest
     * `C__` class prefix; `__closure_` for a closure) and a few flag sets by name, so the prefix reproduces the first and
     * the key carries both.
     * @param array<string, mixed> $classes
     * @return array{string, string}
     */
    private static function dynScope(\Compile\Mir\FunctionDef $fd, array $classes): array
    {
        $n = $fd->name;
        if (\str_starts_with($n, NativeLib::PREFIX)) {
            // (a library's adapter that acts in no class is a plain function)
            return isset(NativeLib::$scope[$n]) ? ['', ''] : ['m:', '__ndyn'];
        }
        if (\str_starts_with($n, '__closure_')) {
            if (!\ctype_digit(\substr($n, 10))) {
                return ['', ''];
            }
            $pre = '__closure_ndyn';
            $cls = '';
        } else {
            $cls = '';
            for ($i = \strpos($n, '__', 1); $i !== false; $i = \strpos($n, '__', $i + 1)) {
                if (isset($classes[\substr($n, 0, $i)])) {
                    $cls = \substr($n, 0, $i);
                }
            }
            if (\str_contains($n, '____clone') || \str_contains($n, '____hook_') || \str_contains($n, '____mc_') || ($cls === '' && \str_starts_with($n, '__'))) {
                // (compiler-synthesized `__mc_` / `__nat_` / `__mir_`, `C____clone`, a hook, `C____mc_defaults`: names the lowering
                // reads specially; a magic method (`C____get`, `C____serialize`) and a method of a user class named `__X` — twig's
                // `__TwigTemplate_…` — are methods like any other)
                return ['', ''];
            }
            $pre = $cls . '__ndyn';
            if ($cls === '' && \strpos($n, '__', 1) !== false) {
                return ['', ''];
            }
        }
        // (prelude code is php's internal functions: it sees every member, so its helper is a prelude body and never shared with user code)
        return [($pre === '__closure_ndyn' ? 'c' : 'm:' . $cls) . ($fd->isPrelude ? ':p' : '') . (isset(self::$bound[$n]) ? ':b' : '') . (isset(self::$rebound[$n]) ? ':r' : '') . (isset(self::$unscoped[$n]) ? ':u' : ''), $pre];
    }

    /** May `unset($o->$name)` (the one target of statement `$s` of `$fd`) become a call of a {@see outlineDynStores} helper? */
    private static function dynUnsetEligible(\Compile\Mir\Unset_ $s, \Compile\Mir\FunctionDef $fd): bool
    {
        if (\count($s->targets) !== 1 || !($s->targets[0] instanceof \Compile\Mir\DynProp_)) {
            return false;
        }
        $o = $s->targets[0]->object;
        $ok = $o instanceof \Compile\Mir\LoadLocal || $o instanceof PropertyAccess_ || $o instanceof \Compile\Mir\ArrayAccess_;
        return $ok && \in_array(self::kind($o->type), ['c', 'o'], true) && \in_array(self::kind($s->targets[0]->name->type), ['s', 'c'], true)
            && !($o instanceof \Compile\Mir\LoadLocal && $o->name === 'this' && isset(self::$rebound[$fd->name]));
    }

    /** May statement `$s` of `$fd` become a call of a {@see outlineDynStores} helper? */
    private static function dynOutEligible(\Compile\Mir\StoreDynProp_ $s, \Compile\Mir\FunctionDef $fd): bool
    {
        $o = $s->object;
        $ok = $o instanceof \Compile\Mir\LoadLocal || $o instanceof PropertyAccess_ || $o instanceof \Compile\Mir\ArrayAccess_;
        if (!$ok || !\in_array(self::kind($o->type), ['c', 'o'], true) || !\in_array(self::kind($s->name->type), ['s', 'c'], true) || $s->value instanceof \Compile\Mir\Box_) {
            return false;
        }
        if ($s->value instanceof \Compile\Mir\RefCell_) {
            $r = $s->value->refSource;
            if ($r instanceof \Compile\Mir\LoadLocal) {
                // (`$o->$n = &$local`: the local, a cell, goes by reference)
                if (self::kind($r->type) !== 'c') {
                    return false;
                }
            } elseif (!($r instanceof \Compile\Mir\ArrayAccess_ && $r->array instanceof \Compile\Mir\LoadLocal) || self::kind($r->array->type) === '' || self::kind($r->index->type) === '') {
                return false;
            }
        } elseif (self::kind($s->value->type) === '' && !($s->value instanceof \Compile\Mir\NullConst)) {
            return false;
        }
        return true;
    }

    /** Lowering the left of `??`: an undefined property reads as null ({@see LowerCells::cellCoalesce}). */
    private bool $quietProp = false;

    /** Is `$o->$prop` a dynamic property of a bag class (static class `$c`, no declared slot of that name)? */
    private function bagProp(Type $t, string $prop): bool
    {
        $c = $t->kind === Type::KIND_OBJ ? \ltrim($t->class ?? '', '\\') : '';
        return $c !== '' && $this->ct->has($c) && $this->ct->classes[$c]->hasBag && $this->ct->classes[$c]->propertyOffset($prop) < 0;
    }

    /** The display name of the receiver's static class (php's messages name the runtime class; a bag class's subclasses are rare). */
    private function bagClassName(Type $t): string
    {
        return \ltrim($this->ct->classes[\ltrim($t->class ?? '', '\\')]->display(), '\\');
    }

    /** The receiver of a bag access, null-guarded; a fresh receiver is refused (its bag would die under the borrow). */
    private function bagRecv(Node $obj, string $what): int
    {
        if ($this->freshObj($obj)) {
            $this->reject('dynamic property ' . $what . ' on a fresh object temp', '');
        }
        $o = $this->expr($obj);
        $this->nullGuard($obj, $o, 'Attempt to ' . ($what === 'store' ? 'assign' : 'read') . ' property on null');
        $this->late[self::BAGSLOT] = true;
        return $o;
    }

    /** `$o->p` of a bag class: the bag's cell, BORROWED; absent → php's "Undefined property" (a warning in php). */
    private function bagRead(PropertyAccess_ $n, ?int $cid = null): int
    {
        if (self::kind($n->type) !== 'c') {
            $this->rejectNode($n);
        }
        $o = $this->bagRecv($n->object, 'read');
        $this->late[self::BAG_GET] = true;
        $w = $this->call(self::BAG_GET, [$o, $this->lit($n->property)], 'i');
        if ($this->quietProp) {
            return $this->cellElemRead($this->orNull($w));
        }
        if ($cid !== null) {
            // (a cell arm serves every bag class of its group: the class named is the object's)
            $ok = $this->f->newBlock();
            $bad = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $bad->id, $ok->id));
            $saved = $this->enterCold($bad);
            $this->raiseUndefined($cid, $this->lit($n->property));
            $this->cur = $saved;
            $this->start($ok);
            return $this->cellElemRead($w);
        }
        $this->raiseIf('eq', $w, 0, true, 'Error', 'Undefined property: ' . $this->bagClassName($n->object->type) . '::$' . $n->property);
        return $this->cellElemRead($w);
    }

    /** Bag word `$w`, or the null cell when absent (0). */
    private function orNull(int $w): int
    {
        $this->cellMark($w);
        $d = $this->cellMark($this->f->newVreg());
        $this->emit(new LirOp('mov', $d, [$w]));
        $has = $this->f->newBlock();
        $none = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $none->id, $has->id));
        $this->start($none);
        $this->emit(new LirOp('const', $d, [], MemoryAbi::CELL_NULL));
        $this->start($has);
        return $d;
    }

    /**
     * The value under bag key `$name` of `$o` (owned, the null cell when absent), about to be written into and put back:
     * taken out, the slot left null so the write separates nothing. A property bound by reference answers its box's value
     * after php's auto-init check and keeps it there (every holder of the box sees it while the write runs).
     * ponytail: so a write through a bound property copies the array; write in the box if that shows up.
     */
    private function bagTake(int $o, int $name): int
    {
        $w = $this->call(self::BAG_GET, [$o, $name], 'i');
        if (Program::$tref !== []) {
            $ref = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->refTest($w, $ref, $go);
            $this->start($ref);
            $this->trefInit($this->refBoxOf($w));
            $this->br($go);
            $this->start($go);
        }
        $cur = $this->cellElemRead($this->orNull($w));
        $this->cellRetain($cur);
        $go = null;
        if (Program::$refCells) {
            $take = $this->f->newBlock();
            $go = $this->f->newBlock();
            $this->refTest($w, $go, $take);
            $this->start($take);
        }
        $this->call(self::BAG_SET, [$o, $name, $this->cellConst(MemoryAbi::CELL_NULL)], '');
        $this->checkExc($this->stmtLive);
        if ($go !== null) {
            $this->br($go);
            $this->start($go);
        }
        return $cur;
    }

    /**
     * A store of owned cell `$v` (the caller's own vreg, {@see trefCopy}) under bag key `$name` of `$o`, before
     * {@see BAG_SET} writes through a bound property's box: the box's type sources check it. A REF `$v` is a new binding.
     */
    private function bagTrefCheck(int $o, int $name, int $v): void
    {
        if (Program::$tref === []) {
            return;
        }
        $this->late[self::BAG_GET] = true;
        $val = $this->f->newBlock();
        $ref = $this->f->newBlock();
        $go = $this->f->newBlock();
        $this->refTest($v, $go, $val);
        $this->start($val);
        $w = $this->call(self::BAG_GET, [$o, $name], 'i');
        $this->refTest($w, $ref, $go);
        $this->start($ref);
        $this->trefCheck($this->refBoxOf($w), $v);
        $this->br($go);
        $this->start($go);
    }

    /**
     * `$o->{$name} = $value` (`$c`: its {@see cellElemWord}) into the bag: the word to store, checked ({@see bagTrefCheck}), and the assignment's result
     * word. A statically typed result keeps the word as given: a coercion changed its kind.
     * @return int[]
     */
    private function bagStoreWord(int $o, int $name, Node $value, int $c): array
    {
        if (Program::$tref === []) {
            return [$c, $c];
        }
        $v = $this->trefCopy($c);
        $under = self::under($value);
        $res = $v;
        if (!\in_array(self::kind($under->type), ['c', ''], true) && $under->kind !== Node::KIND_NULL_CONST) {
            $this->cellRetain($v);
            $this->holdCellResult($c);
            $res = $c;
        }
        $this->bagTrefCheck($o, $name, $v);
        return [$v, $res];
    }

    /** `$o->p = v` of a bag class: the value's owned cell moves into the bag (the old one dropped after). */
    private function bagStore(StoreProperty $n): int
    {
        $o = $this->bagRecv($n->object, 'store');
        $c = $this->cellElemWord($n->value);
        $name = $this->lit($n->property);
        [$v, $res] = $this->bagStoreWord($o, $name, $n->value, $c);
        $this->late[self::BAG_SET] = true;
        $this->call(self::BAG_SET, [$o, $name, $v], '');
        $this->checkExc($this->stmtLive);
        return $this->assignResult($n->value, $res);
    }

    /** `isset($o->p)` of a bag class: present and not null. */
    private function bagIsset(PropertyAccess_ $t): int
    {
        $o = $this->bagRecv($t->object, 'read');
        $this->late[self::BAG_GET] = true;
        $w = $this->call(self::BAG_GET, [$o, $this->lit($t->property)], 'i');
        $a = $this->f->newVreg();
        $this->emit(new LirOp('cset', $a, [$w], 0, true, '', 'ne'));
        $b = $this->f->newVreg();
        $this->emit(new LirOp('cset', $b, [$w, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'ne'));
        $d = $this->f->newVreg();
        $this->emit(new LirOp('and', $d, [$a, $b]));
        return $d;
    }

    /** `unset($o->p)` of a bag class. */
    private function bagUnset(PropertyAccess_ $t): void
    {
        $o = $this->bagRecv($t->object, 'read');
        $this->late[self::BAG_UNSET] = true;
        $this->call(self::BAG_UNSET, [$o, $this->lit($t->property)], '');
        $this->checkExc($this->stmtLive);
    }

    /** Does `$c` or a class below it declare `$prop` (a store through an imprecise static type is not dynamic)? */
    private function subDeclares(string $c, string $prop): bool
    {
        foreach ($this->ct->classes as $k => $cd) {
            if ($cd->propertyOffset($prop) >= 0 && $this->ct->isA((string)$k, $c)) {
                return true;
            }
        }
        return false;
    }

    /** A `readonly class` (or one under it): php refuses a dynamic property with an Error, not the deprecation. */
    private function readonlyChain(string $c): bool
    {
        for ($k = $c; $k !== '' && $this->ct->has($k); $k = $this->ct->classes[$k]->parent) {
            if ($this->ct->classes[$k]->isReadonlyClass) {
                return true;
            }
        }
        return false;
    }

    /** php's deprecation of a dynamic store on a class without a bag, raised as an Error. */
    private function dynStoreError(StoreProperty $n, string $c): int
    {
        $this->expr($n->object);
        $cls = \ltrim($this->ct->classes[$c]->display(), '\\');
        $this->raiseText($this->readonlyChain($c) ? 'Cannot create dynamic property ' . $cls . '::$' . $n->property
            : 'Creation of dynamic property ' . $cls . '::$' . $n->property . ' is deprecated');
        $k = self::kind($n->type);
        return $this->cellZero($k === '' ? 'i' : $k);
    }

    /** `(object)$array`: a fresh stdClass whose bag is the array (shared copy-on-write, boxed to cells when typed). */
    private function arrayToObject(Node $op): int
    {
        if (!$this->ct->has('stdClass')) {
            $this->reject('cast to object', '');
        }
        if (NativeLib::$building) {
            return $this->importCall('ob', '', [$op], [], Type::obj('stdClass'), $op);
        }
        $a = $this->expr($op);
        if (!$this->freshArr($op)) {
            $this->call(ArrayRuntime::RETAIN, [$a], '');
        }
        $this->late[self::TOBAG] = true;
        $bag = $this->call(self::TOBAG, [$a], 'i');
        $this->checkExc($this->stmtLive);
        $p = $this->newBare('stdClass');
        $this->emit(new LirOp('st', -1, [$bag, $p], $this->ct->classes['stdClass']->bagOffset()));
        return $p;
    }

    /**
     * `(object)$v` of a cell, php's rules per kind (EmitLlvmExpr's cast): an object is itself (retained), an array a
     * stdClass over a cell copy of it, null an empty stdClass, a scalar `{"scalar": v}`. A cell, owned on every path.
     */
    private function cellToObject(Node $op): int
    {
        if (!$this->ct->has('stdClass')) {
            $this->reject('cast to object', '');
        }
        if (NativeLib::$building) {
            return $this->importCall('ob', '', [$op], [], Type::cell(), $op);
        }
        $c = $this->cellOf($op);
        $own = $this->cellOwned($op);
        $mark = \count($this->tmpV);
        if ($own) {
            $this->pushTmp($c, 'c');
        }
        $d = $this->cellMark($this->f->newVreg());
        $bagIn = $this->f->newVreg();
        $isObj = $this->f->newBlock();
        $notObj = $this->f->newBlock();
        $isArr = $this->f->newBlock();
        $notArr = $this->f->newBlock();
        $isNull = $this->f->newBlock();
        $scalar = $this->f->newBlock();
        $mk = $this->f->newBlock();
        $join = $this->f->newBlock();
        $tag = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        $this->emit(new LirOp('cbr', -1, [$tag], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $isObj->id, $notObj->id));
        $this->start($isObj);
        $this->cellRetain($c);
        $this->emit(new LirOp('mov', $d, [$c]));
        $this->br($join);
        $this->start($notObj);
        $this->emit(new LirOp('cbr', -1, [$tag], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $isArr->id, $notArr->id));
        $this->start($isArr);
        $p = $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK);
        $this->call(ArrayRuntime::RETAIN, [$p], '');
        $this->emit(new LirOp('mov', $bagIn, [$p]));
        $this->br($mk);
        $this->start($notArr);
        $this->emit(new LirOp('cbr', -1, [$c, $this->cellConst(MemoryAbi::CELL_NULL)], 0, false, '', 'eq', $isNull->id, $scalar->id));
        $this->start($isNull);
        $this->emit(new LirOp('const', $bagIn, [], 0));
        $this->br($mk);
        $this->start($scalar);
        $tmp = "\0objsc" . (string)$this->kfN++;
        $this->locals[$tmp] = $c;
        $this->localKind[$tmp] = 'c';
        $lit = new \Compile\Mir\ArrayLit([new \Compile\Mir\ArrayElement_(new \Compile\Mir\StringConst('scalar', Type::string_()), new \Compile\Mir\LoadLocal($tmp, Type::cell()))],
            Type::assoc(Type::string_(), Type::cell()));
        $this->emit(new LirOp('mov', $bagIn, [$this->arrayLit($lit)]));
        $this->start($mk);
        $this->late[self::TOBAG] = true;
        $bag = $this->call(self::TOBAG, [$bagIn], 'i');
        $this->checkExc($this->stmtLive);
        $o = $this->newBare('stdClass');
        $this->emit(new LirOp('st', -1, [$bag, $o], $this->ct->classes['stdClass']->bagOffset()));
        $this->emit(new LirOp('mov', $d, [$this->boxPayload($o, MemoryAbi::CELL_TAG_OBJ)]));
        $this->start($join);
        $this->truncTmp($mark);
        if ($own) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /** A fresh object of class `$c` with no constructor and no declared defaults to run (stdClass). */
    private function newBare(string $c): int
    {
        $this->usedClasses[$c] = true;
        $size = $this->ct->instanceSize($c);
        $new = ObjectRuntime::newSym($size);
        $desc = $this->adrSym($this->ct->descSym($c));
        return $this->call($new, $new === ObjectRuntime::NEW ? [$this->kInt($size), $desc] : [$desc], 'i');
    }

    // ── dynamic property names: `$o->$name` ─────────────────────────

    /**
     * The receiver of a dynamic-name access as a cell: [cell, owned, class]. An object operand is boxed borrowed (a fresh
     * one is refused); the cell paths ({@see LowerCellObjects}) then pick the class arm, among `class` and its subclasses
     * when the operand's type names one ('' for a cell: every class).
     * @return array{int, bool, string}
     */
    private function dynRecv(Node $obj, string $msg, bool $guard = true): array
    {
        if (self::kind($obj->type) === 'c') {
            [$c, $owned] = $this->cellRecv($obj);
            return [$c, $owned, ''];
        }
        if (self::kind($obj->type) !== 'o') {
            $this->reject('dynamic property name on', $obj->type->toString());
        }
        $o = $this->expr($obj);
        if ($guard) {
            $this->nullGuard($obj, $o, $msg . 'null');
        }
        // an object temporary (`f()->$n`): its +1 rides the box, the caller drops it
        $owned = $this->freshObj($obj);
        // a receiver of a known class takes the arms of that class and its subclasses only, not of every class (a
        // rebound closure's `$this` is whatever object the bind gave it)
        $cls = $obj->type->kind === Type::KIND_OBJ && !$this->reboundThis($obj) ? \ltrim($obj->type->class ?? '', '\\') : '';
        $c = $this->boxPayload($o, MemoryAbi::CELL_TAG_OBJ);
        if ($owned) {
            $this->pushTmp($c, 'c');
        }
        return [$c, $owned, $this->ct->has($cls) ? $cls : ''];
    }

    /**
     * `$o->__isset(...)` as 0/1: php judges whatever it returns by truthiness, an untyped one too (`'0'` is false).
     * @param Node[] $args
     */
    private function issetAnswer(string $fn, int $o, array $args): int
    {
        $rt = ($this->callees[$fn] ?? null)?->returnType;
        if ($rt === null || self::kind($rt) === 'i') {
            return $this->callMethod($fn, $o, $args, $this->stmtLive);
        }
        $tmp = '__is' . (string)$this->kfN++;
        $this->localKind[$tmp] = 'o';
        $this->locals[$tmp] = $o;
        $mc = new \Compile\Mir\MethodCall_(new \Compile\Mir\LoadLocal($tmp, Type::obj($this->callees[$fn]->params[0]->type->class ?? '')), '__isset', $args, $rt);
        $mc->direct = $fn;
        $d = $this->f->newVreg();
        $yes = $this->f->newBlock();
        $no = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->cond($mc, $yes, $no);
        $this->start($yes);
        $this->emit(new LirOp('const', $d, [], 1));
        $this->br($join);
        $this->start($no);
        $this->emit(new LirOp('const', $d, [], 0));
        $this->br($join);
        $this->start($join);
        return $d;
    }

    private int $nStrLocal = 0;

    /** String vreg `$s` as a read of a fresh synthetic local (borrowed), to pass a lowered name as a call argument. */
    private function strLocal(int $s): \Compile\Mir\LoadLocal
    {
        $name = "\0slocal" . (string)$this->nStrLocal++;
        $this->locals[$name] = $s;
        $this->localKind[$name] = 's';
        return new \Compile\Mir\LoadLocal($name, Type::string_());
    }

    /** The name operand of a dynamic access as a string vreg: [vreg, fresh] (a fresh one is held as a temp; the caller releases it). @return array{int, bool} */
    private function dynName(Node $name): array
    {
        $s = $this->strOperand($name);
        $fresh = $this->freshStr($name);
        if ($fresh) {
            $this->pushTmp($s, 's');
        }
        return [$s, $fresh];
    }

    /**
     * Branch on runtime property name `$nm` over class `$k`'s declared properties: `$arm($prop)` per match, `$miss()`
     * otherwise; each returns a value of class `$rk` ('' none), joined.
     * @param callable(string): int $arm
     * @param callable(): int $miss
     */
    private function nameSwitch(string $k, int $nm, string $rk, callable $arm, callable $miss): int
    {
        $d = $this->cellJoinVreg($rk);
        $join = $this->f->newBlock();
        $only = $this->ptabNameOnly[$k] ?? null;
        foreach ($this->ct->classes[$k]->propertyNames as $prop) {
            if (isset($this->ct->classes[$k]->virtualProps[$prop]) && ($this->ct->classes[$k]->propHooks[$prop] ?? []) === []) {
                continue;
            }
            if ($only !== null && !isset($only[$this->ct->classes[$k]->propDisplayName($prop)])) {
                // the arms of a table class keep only its code rows; the table answered every other name
                continue;
            }
            $hit = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->strIsLit($nm, $this->ct->classes[$k]->propDisplayName($prop), $hit, $next);
            $this->start($hit);
            $r = $arm($prop);
            if ($rk !== '') {
                $this->emit(new LirOp('mov', $d, [$r]));
            }
            $this->br($join);
            $this->start($next);
        }
        $r = $miss();
        if ($rk !== '') {
            $this->emit(new LirOp('mov', $d, [$r]));
        }
        $this->br($join);
        $this->start($join);
        return $d;
    }

    /**
     * Branch on string `$s` == `$lit`: the literal's own address (a name the program spelled), then the length and
     * the first byte inline, the byte compare last.
     */
    private function strIsLit(int $s, string $lit, LirBlock $yes, LirBlock $no): void
    {
        $c1 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$s, $this->lit($lit)], 0, false, '', 'eq', $yes->id, $c1->id));
        $this->start($c1);
        $this->strIsLitBytes($s, $lit, $yes, $no);
    }

    /** {@see strIsLit} past the address test: the length, the first byte, the bytes. */
    private function strIsLitBytes(int $s, string $lit, LirBlock $yes, LirBlock $no): void
    {
        $c2 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->ldw($s, MemoryAbi::STRING_LEN_OFFSET)], \strlen($lit), true, '', 'ne', $no->id, $c2->id));
        $this->start($c2);
        if ($lit === '') {
            $this->br($yes);
            return;
        }
        $b0 = $this->f->newVreg();
        $this->emit(new LirOp('ldb', $b0, [$s]));
        $c3 = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$b0], \ord($lit[0]), true, '', 'ne', $no->id, $c3->id));
        $this->start($c3);
        if (\strlen($lit) === 1) {
            $this->br($yes);
            return;
        }
        $eq = $this->call(ArrayRuntime::STR_EQ, [$s, $this->lit($lit)], 'i');
        $this->emit(new LirOp('cbr', -1, [$eq], 0, true, '', 'ne', $yes->id, $no->id));
    }

    /** Names past which a dynamic read probes its site's inline cache first ({@see dynPropRead}). */
    private const DYN_READ_IC_NAMES = 6;

    /**
     * Can an inline-cache hit of {@see dynPropRead} read `$slot` of class `$k` (its arm {@see readSig} `$sig`)? A visible
     * hookless int or untyped slot with no init test: the word at the slot's offset, boxed by the cached kind
     * (0 untyped, 1 int).
     */
    private function dynReadIcKind(string $k, string $slot, string $sig): int
    {
        if (!\str_starts_with($sig, 'slot:') || isset(Program::$tref[$k . '::' . $slot]) || $this->hookFn(Type::obj($k), $slot, 'get') !== ''
            || $this->ct->classes[$k]->initChecked($slot)) {
            return -1;
        }
        $t = $this->slotType($k, $slot);
        $sk = self::kind($t);
        if ($sk === 'c') {
            return 0;
        }
        return $sk === 'i' && $t->kind === Type::KIND_INT ? 1 : -1;
    }

    /**
     * `$o->$name` read: a BORROWED cell — a declared property's class arm, the bag, or php's "Undefined property". Each
     * arm answers +1 and the site holds the joined cell once (one held word per site, not one per class and name: a
     * 4-class receiver held 9 cells live across the whole function, its loop counters spilled). Classes that read every
     * name alike share an arm.
     */
    private function dynPropRead(\Compile\Mir\DynProp_ $n): int
    {
        if (NativeLib::$building) {
            return $this->held($this->importCall($this->quietProp ? 'dq' : 'dg', '', [$n->object, $n->name], [], Type::cell(), $n, $this->scopeClass()), Type::cell());
        }
        if (self::kind($n->type) !== 'c') {
            $this->rejectNode($n);
        }
        if (self::throwsRecv($n->object)) {
            $this->expr($n->object);
            return $this->cellConst(MemoryAbi::CELL_NULL);
        }
        $mark = \count($this->tmpV);
        // a rebound closure's `$this` (LowerClosures::reboundThis): its members are not checked against a scope
        $any = $this->anyVis;
        $this->anyVis = $any || $this->reboundThis($n->object);
        [$c, $owned, $base] = $this->dynRecv($n->object, 'Attempt to read property on ');
        [$nm, $nmFresh] = $this->dynName($n->name);
        $h = (self::dynWide($n->object->type) || $this->reboundThis($n->object)) && self::kind($n->name->type) !== '' ? $this->cellShareDyn('R', $this->quietProp) : '';
        // (a shared helper answers the same +1 cell the inline switch does: {@see LowerCellShare})
        $d = $h !== '' ? $this->cellShareCall($h, $c, $n->line, [$this->strLocal($nm)]) : $this->dynReadByName($c, $nm, $base, self::kind($n->object->type) === 'o');
        $this->holdCellResult($d);
        $this->anyVis = $any;
        $this->truncTmp($mark);
        if ($nmFresh) {
            $this->release($nm);
        }
        if ($owned) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /**
     * {@see dynPropRead}'s +1 cell, name first: the name's address against each literal the receiver's classes declare
     * (a name the program spelled is that literal), then their bytes; per name, one arm per group of classes that read
     * it alike ({@see readSig}) — one group (a slot every class has at one offset, typical of inheritance): no class
     * test at all. A name no class declares: `__get(name)`, the bag, or php's "Undefined property" per class. A site
     * whose classes declare more than {@see DYN_READ_IC_NAMES} names probes a per-site inline cache first: four
     * (class id, name address, slot offset, kind) entries, filled round-robin by the arms of a literal name whose read
     * is a plain slot ({@see dynReadIcKind}). `$isObj`: the receiver is a non-null object (no tag test).
     */
    private function dynReadByName(int $c, int $nm, string $base, bool $isObj): int
    {
        $d = $this->cellJoinVreg('c');
        $join = $this->f->newBlock();
        if (!$isObj) {
            $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
            $bad = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $ok->id));
            if (!$this->quietProp) {
                $saved = $this->enterCold($bad);
                // php's `Attempt to read property "name" on string`
                $this->raiseParts('Error', [[$this->lit('Attempt to read property "'), 's'], [$nm, 's'], [$this->lit('" on '), 's'], [$c, 'v']]);
                $this->cur = $saved;
            } else {
                $this->start($bad);
                $this->emit(new LirOp('mov', $d, [$this->cellConst(MemoryAbi::CELL_NULL)]));
                $this->br($join);
            }
            $this->start($ok);
        }
        foreach (['name', 'value'] as $ep) {
            // an enum case: `name` (and `value` of a backed one) read the case tables; an enum need not be a class of the table
            $isEp = $this->f->newBlock();
            $aft = $this->f->newBlock();
            $this->strIsLitBytes($nm, $ep, $isEp, $aft);
            $this->start($isEp);
            $ed = $this->cellEnumProp($c, $ep);
            $this->br($aft);
            if ($ed !== null) {
                $this->start($ed[1]);
                $this->emit(new LirOp('mov', $d, [$ed[0]]));
                $this->br($join);
            }
            $this->start($aft);
        }
        $name = $this->bindCellRecv($c);
        /** @var string[] $classes */
        $classes = [];
        /** @var array<string, array<string, string>> $slots class → display name → its slot (the first one, as php) */
        $slots = [];
        /** @var array<string, bool> $names */
        $names = [];
        foreach ($this->ct->classes as $k => $cd) {
            $k = (string)$k;
            if (!$this->cellArmClass($k) || ($base !== '' && !$this->ct->isA($k, $base))) {
                continue;
            }
            $classes[] = $k;
            $slots[$k] = [];
            foreach ($cd->propertyNames as $prop) {
                if (isset($cd->virtualProps[$prop]) && ($cd->propHooks[$prop] ?? []) === []) {
                    continue;
                }
                $dn = $cd->propDisplayName($prop);
                if (!isset($slots[$k][$dn])) {
                    $slots[$k][$dn] = $prop;
                    $names[$dn] = true;
                }
            }
        }
        if ($classes === []) {
            $this->emit(new LirOp('trap'));
            $this->start($join);
            return $d;
        }
        // (the class id is loaded where an arm needs it: a name every class reads alike loads none)
        $miss = function (string $k, Node $recv, int $cid) use ($nm): int {
            $cd = $this->ct->classes[$k];
            $get = $this->ct->methodFn($k, '__get');
            // an undeclared name: php's __get with it (under `??` / isset only when `__isset` says it is set: a class
            // with `__get` alone leaves the name to its bag, else unset)
            if ($get !== '' && !($this->quietProp && $this->ct->methodFn($k, '__isset') === '')) {
                $isFn = $this->quietProp ? $this->ct->methodFn($k, '__isset') : '';
                if ($isFn !== '') {
                    $t = $this->issetAnswer($isFn, $this->expr($recv), [$this->strLocal($nm)]);
                    $res = $this->cellJoinVreg('c');
                    $yes = $this->f->newBlock();
                    $no = $this->f->newBlock();
                    $jn = $this->f->newBlock();
                    $this->emit(new LirOp('cbr', -1, [$t], 0, true, '', 'ne', $yes->id, $no->id));
                    $this->start($no);
                    $this->emit(new LirOp('mov', $res, [$this->cellConst(MemoryAbi::CELL_NULL)]));
                    $this->br($jn);
                    $this->start($yes);
                    $r = $this->magicGet(new PropertyAccess_($recv, '', Type::cell()), $get, true, $this->strLocal($nm));
                    $this->cellRetain($r);
                    $this->emit(new LirOp('mov', $res, [$r]));
                    $this->br($jn);
                    $this->start($jn);
                    return $res;
                }
                $r = $this->magicGet(new PropertyAccess_($recv, '', Type::cell()), $get, true, $this->strLocal($nm));
                $this->cellRetain($r);
                return $r;
            }
            if (!$cd->hasBag) {
                if (!$this->quietProp) {
                    $this->raiseUndefined($cid, $nm);
                }
                return $this->cellConst(MemoryAbi::CELL_NULL);
            }
            $this->late[self::BAGSLOT] = true;
            $this->late[self::BAG_GET] = true;
            $w = $this->call(self::BAG_GET, [$this->expr($recv), $nm], 'i');
            if ($this->quietProp) {
                $r = $this->cellElemRead($this->orNull($w));
                $this->cellRetain($r);
                return $r;
            }
            $ok = $this->f->newBlock();
            $bad = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$w], 0, true, '', 'eq', $bad->id, $ok->id));
            $saved = $this->enterCold($bad);
            $this->raiseUndefined($cid, $nm);
            $this->cur = $saved;
            $this->start($ok);
            $r = $this->cellElemRead($w);
            $this->cellRetain($r);
            return $r;
        };
        $missKey = fn(string $k): string => $this->ct->classes[$k]->hasBag ? 'bag:' . $k : 'get:' . $this->ct->methodFn($k, '__get') . ($this->quietProp ? ':' . $this->ct->methodFn($k, '__isset') : '');
        if ($this->ptabOn()) {
            // a shared helper: the property-name table serves every class but those that keep their arms (LowerPtab)
            $resid = \array_values(\array_filter($classes, fn(string $k): bool => $this->ptabResidual($k)));
            $tab = \array_values(\array_diff($classes, $resid));
            if ($tab !== []) {
                $resB = $this->f->newBlock();
                $this->ptabSplit($c, $resid, $resB);
                // the arms left: the residual classes, and the code rows of the others (LowerPtab::ptabCodeRow)
                $codeNames = $this->ptabCodeNames($tab);
                $this->dynReadTab($c, $nm, $name, $tab, $miss, $missKey, $d, $join, $codeNames === [] ? null : $resB);
                if ($resid === [] && $codeNames === []) {
                    $this->start($join);
                    return $d;
                }
                $this->start($resB);
                $classes = $resid;
                foreach ($codeNames as $k => $dns) {
                    $classes[] = $k;
                    $slots[$k] = \array_intersect_key($slots[$k], $dns);
                }
                $names = [];
                foreach ($classes as $k) {
                    foreach ($slots[$k] as $dn => $_) {
                        $names[(string)$dn] = true;
                    }
                }
            }
        }
        $ic = '';
        if (\count($names) > self::DYN_READ_IC_NAMES) {
            $ic = 'nrt_icp_' . $this->f->symbol . '_' . (string)$this->f->nextVreg;
            $this->rt->bss[$ic] = self::IC_ENTRY * self::IC_WAYS + 8;
            $this->dynReadIcProbe($ic, $c, $this->cellCid($c), $nm, $d, $join);
        }
        /** @var array<string, LirBlock> $hit */
        $hit = [];
        foreach ($names as $dn => $_) {
            $dn = (string)$dn;
            $hit[$dn] = $this->f->newBlock();
            $next = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$nm, $this->lit($dn)], 0, false, '', 'eq', $hit[$dn]->id, $next->id));
            $this->start($next);
        }
        // (the miss: also where a declared name goes for a class that does not declare it)
        $missB = $this->f->newBlock();
        $left = \count($names);
        foreach ($names as $dn => $_) {
            $dn = (string)$dn;
            $next = --$left === 0 ? $missB : $this->f->newBlock();
            $this->strIsLitBytes($nm, $dn, $hit[$dn], $next);
            if ($left > 0) {
                $this->start($next);
            }
        }
        $this->start($missB);
        /** @var array<string, string[]> $groups */
        $groups = [];
        foreach ($classes as $k) {
            $groups[$missKey($k)][] = $k;
        }
        $this->cidSwitch($groups, $this->cellCid($c), $name, $miss, 'c', $d, $join);
        foreach ($names as $dn => $_) {
            $dn = (string)$dn;
            $this->start($hit[$dn]);
            $groups = [];
            $lacking = false;
            foreach ($classes as $k) {
                if (isset($slots[$k][$dn])) {
                    $groups[$this->readSig($k, $slots[$k][$dn])][] = $k;
                } else {
                    $lacking = true;
                }
            }
            $arm = function (string $k, Node $recv, int $cid) use ($slots, $dn, $ic, $nm): int {
                $slot = $slots[$k][$dn];
                if ($ic !== '') {
                    $kind = $this->dynReadIcKind($k, $slot, $this->readSig($k, $slot));
                    if ($kind >= 0) {
                        $this->dynReadIcFill($ic, $cid, $nm, $dn, $this->ct->classes[$k]->propertyOffset($slot), $kind);
                    }
                }
                return $this->cellReadArm($k, $recv, $cid, $slot, true);
            };
            $this->cidSwitch($groups, $this->cellCid($c), $name, $arm, 'c', $d, $join, $lacking ? $missB : null);
        }
        $this->start($join);
        return $d;
    }

    /**
     * {@see dynReadByName}'s cache probe: each entry's (class id, name address) against `$cid` / `$nm`; a hit reads the
     * word at the cached offset of object cell `$c` as its kind (+1) into `$d` and goes to `$join`, a miss falls through.
     */
    private function dynReadIcProbe(string $ic, int $c, int $cid, int $nm, int $d, LirBlock $join): void
    {
        $base = $this->adrSym($ic);
        $e = $this->f->newVreg();
        $hit = $this->f->newBlock();
        $miss = $this->f->newBlock();
        for ($j = 0; $j < self::IC_WAYS; $j++) {
            $k1Ok = $this->f->newBlock();
            $found = $this->f->newBlock();
            $next = $j + 1 < self::IC_WAYS ? $this->f->newBlock() : $miss;
            $this->emit(new LirOp('cbr', -1, [$this->ldw($base, self::IC_ENTRY * $j), $cid], 0, false, '', 'eq', $k1Ok->id, $next->id));
            $this->start($k1Ok);
            $this->emit(new LirOp('cbr', -1, [$this->ldw($base, self::IC_ENTRY * $j + 8), $nm], 0, false, '', 'eq', $found->id, $next->id));
            $this->start($found);
            $this->emit(new LirOp('addi', $e, [$base], self::IC_ENTRY * $j, true));
            $this->br($hit);
            if ($j + 1 < self::IC_WAYS) {
                $this->start($next);
            }
        }
        $this->start($hit);
        $at = $this->alu('add', $this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK), $this->ldw($e, 16));
        $w = $this->ldw($at, 0);
        $isInt = $this->f->newBlock();
        $isCell = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->ldw($e, 24)], 0, true, '', 'ne', $isInt->id, $isCell->id));
        $this->start($isCell);
        $v = $this->cellElemRead($w);
        $this->cellRetain($v);
        $this->emit(new LirOp('mov', $d, [$v]));
        $this->br($join);
        $this->start($isInt);
        $this->emit(new LirOp('mov', $d, [$this->boxInt($w)]));
        $this->br($join);
        $this->start($miss);
    }

    /**
     * Fill the next entry of {@see dynReadByName}'s cache with (`$cid`, `$nm`, `$off`, `$kind`) when `$nm` is literal
     * `$dn` itself: an immortal address, never reused by another string.
     */
    private function dynReadIcFill(string $ic, int $cid, int $nm, string $dn, int $off, int $kind): void
    {
        $fill = $this->f->newBlock();
        $done = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$nm, $this->lit($dn)], 0, false, '', 'eq', $fill->id, $done->id));
        $this->start($fill);
        $base = $this->adrSym($ic);
        $i = $this->ldw($base, self::IC_ENTRY * self::IC_WAYS);
        $e = $this->alu('add', $base, $this->aluK('lsli', $this->aluK('andi', $i, self::IC_WAYS - 1), 5));
        $this->emit(new LirOp('st', -1, [$cid, $e], 0));
        $this->emit(new LirOp('st', -1, [$nm, $e], 8));
        $this->emit(new LirOp('st', -1, [$this->kInt($off), $e], 16));
        $this->emit(new LirOp('st', -1, [$this->kInt($kind), $e], 24));
        $this->emit(new LirOp('st', -1, [$this->aluK('addi', $i, 1), $base], self::IC_ENTRY * self::IC_WAYS));
        $this->start($done);
    }

    /**
     * `isset($o->$name)`: per class, a declared name visible from the scope is its slot's isset, an inaccessible or
     * undeclared one asks `__isset(name)` when the class has it, else the bag (undeclared) or false; a non-object
     * (or null) receiver is not set. Nothing raises.
     */
    /**
     * `unset($o->$name)`: per class, a declared name visible from the scope is the slot's unset, an inaccessible or
     * undeclared one asks `__unset(name)` when the class has it, else the bag (undeclared) or nothing. A non-object
     * receiver does nothing (php).
     */
    private function dynPropUnset(\Compile\Mir\DynProp_ $t): void
    {
        if (NativeLib::$building) {
            $this->importCall('du', '', [$t->object, $t->name], [], Type::void(), $t, $this->scopeClass());
            return;
        }
        $mark = \count($this->tmpV);
        [$c, $owned, $base] = $this->dynRecv($t->object, 'Attempt to modify property on ');
        [$nm, $nmFresh] = $this->dynName($t->name);
        $magic = function (string $k, Node $recv) use ($nm): int {
            $this->callMethod($this->ct->methodFn($k, '__unset'), $this->expr($recv), [$this->strLocal($nm)], $this->stmtLive);
            return $this->kInt(0);
        };
        // an undeclared name (or one a class answers through __unset): __unset, the bag, or nothing
        $miss = function (string $k, Node $recv) use ($nm, $magic): int {
            if ($this->ct->methodFn($k, '__unset') !== '') {
                return $magic($k, $recv);
            }
            if ($this->ct->classes[$k]->hasBag) {
                $this->late[self::BAGSLOT] = true;
                $this->late[self::BAG_UNSET] = true;
                $this->call(self::BAG_UNSET, [$this->expr($recv), $nm], '');
                $this->checkExc($this->stmtLive);
            }
            return $this->kInt(0);
        };
        $arm = function (string $k, Node $recv, int $cid) use ($nm, $magic, $miss): int {
            return $this->nameSwitch($k, $nm, 'i', function (string $p) use ($k, $recv, $magic, $cid): int {
                $g = $this->propKeyOf($k, $p, '__unset');
                if (\str_starts_with($g, 'magic:')) {
                    return $magic($k, $recv);
                }
                if (\str_starts_with($g, 'vis:')) {
                    $this->visErr($g, $p, $cid);
                    return $this->kInt(0);
                }
                if ($g === 'none') {
                    return $this->kInt(0);
                }
                $this->propUnset(new PropertyAccess_($recv, $p, Type::cell()));
                return $this->kInt(0);
            }, fn(): int => $miss($k, $recv));
        };
        $resid = null;
        if ($this->ptabUnsetOn()) {
            // a shared helper: the property-name table serves every class but those that keep their arms (LowerPtab)
            $all = [];
            foreach ($this->ct->classes as $k => $_) {
                if ($this->cellArmClass((string)$k) && ($base === '' || $this->ct->isA((string)$k, $base))) {
                    $all[] = (string)$k;
                }
            }
            $resid = \array_values(\array_filter($all, fn(string $k): bool => $this->ptabResidual($k)));
            $tab = \array_values(\array_diff($all, $resid));
            if ($tab === []) {
                $resid = null;
            } else {
                $jn = $this->f->newBlock();
                $obj = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $jn->id, $obj->id));
                $this->start($obj);
                $resB = $this->f->newBlock();
                $this->ptabSplit($c, $resid, $resB);
                $missKey = fn(string $k): string => $this->ct->methodFn($k, '__unset') !== '' ? 'unset:' . $this->ct->methodFn($k, '__unset') : ($this->ct->classes[$k]->hasBag ? 'bag' : 'none');
                // the arms left: the residual classes, and the code rows of the others (LowerPtab::ptabCodeRow)
                $this->ptabNameOnly = $this->ptabCodeNames($tab);
                $this->dynUnsetTab($c, $nm, $this->bindCellRecv($c), $tab, fn(string $k, Node $recv, int $cid): int => $miss($k, $recv), $missKey, $jn, $this->ptabNameOnly === [] ? null : $resB);
                $resid = \array_merge($resid, \array_keys($this->ptabNameOnly));
                if ($resid !== []) {
                    $this->start($resB);
                    $this->ptabOnly = $resid;
                    $this->cellObjSwitch($c, 'i', fn(string $k): string => $k, $arm, fn(): int => $this->kInt(0), '', $base);
                    $this->ptabOnly = null;
                }
                $this->ptabNameOnly = null;
                $this->start($jn);
            }
        }
        if ($resid === null) {
            $this->cellObjSwitch($c, 'i', fn(string $k): string => $k, $arm, fn(): int => $this->kInt(0), '', $base);
        }
        $this->truncTmp($mark);
        if ($nmFresh) {
            $this->release($nm);
        }
        if ($owned) {
            $this->cellDrop($c);
        }
    }

    /** @var array<int, bool> DynProp_ nodes (spl_object_id) whose receiver {@see dynPropIsset} already tested for null */
    private array $nonNullRecv = [];

    private function dynPropIsset(\Compile\Mir\DynProp_ $t): int
    {
        if (NativeLib::$building) {
            return $this->importCall('dx', '', [$t->object, $t->name], [], Type::bool_(), $t, $this->scopeClass());
        }
        if (self::throwsRecv($t->object)) {
            $this->expr($t->object);
            return $this->kInt(0);
        }
        if (self::kind($t->object->type) === 'o' && self::mayBeNull($t->object) && !isset($this->nonNullRecv[\spl_object_id($t)])) {
            if ($this->freshObj($t->object)) {
                $this->reject('isset of a dynamic property of a nullable object', $t->object->type->toString());
            }
            // a null receiver is not set; any other object goes through the switch below
            $o = $this->expr($t->object);
            $tmp = '__dn' . (string)$this->kfN++;
            $this->localKind[$tmp] = 'o';
            $this->locals[$tmp] = $o;
            $d = $this->f->newVreg();
            $nz = $this->f->newBlock();
            $join = $this->f->newBlock();
            $this->emit(new LirOp('const', $d, [], 0));
            $this->emit(new LirOp('cbr', -1, [$o], 0, true, '', 'eq', $join->id, $nz->id));
            $this->start($nz);
            $inner = new \Compile\Mir\DynProp_(new \Compile\Mir\LoadLocal($tmp, $t->object->type), $t->name, $t->type);
            $this->nonNullRecv[MirFixups::note($inner)] = true;
            $this->emit(new LirOp('mov', $d, [$this->dynPropIsset($inner)]));
            $this->br($join);
            $this->start($join);
            return $d;
        }
        $mark = \count($this->tmpV);
        [$c, $owned, $base] = $this->dynRecv($t->object, '');
        [$nm, $nmFresh] = $this->dynName($t->name);
        if ((self::dynWide($t->object->type) || $this->reboundThis($t->object)) && self::kind($t->name->type) !== '' && ($h = $this->cellShareDyn('D', false)) !== '') {
            $d = $this->cellShareCall($h, $c, $t->line, [$this->strLocal($nm)]);
            $this->truncTmp($mark);
            if ($nmFresh) {
                $this->release($nm);
            }
            if ($owned) {
                $this->cellDrop($c);
            }
            return $d;
        }
        $magic = function (string $k, Node $recv) use ($nm): int {
            return $this->issetAnswer($this->ct->methodFn($k, '__isset'), $this->expr($recv), [$this->strLocal($nm)]);
        };
        // an undeclared name (or one a class answers through __isset): __isset, the bag, or not set
        $miss = function (string $k, Node $recv) use ($nm, $magic): int {
            if ($this->ct->methodFn($k, '__isset') !== '') {
                return $magic($k, $recv);
            }
            if (!$this->ct->classes[$k]->hasBag) {
                return $this->kInt(0);
            }
            $this->late[self::BAGSLOT] = true;
            $this->late[self::BAG_GET] = true;
            $w = $this->call(self::BAG_GET, [$this->expr($recv), $nm], 'i');
            $v = $this->cellElemRead($this->orNull($w));
            $d = $this->f->newVreg();
            $this->emit(new LirOp('cset', $d, [$v, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'ne'));
            return $d;
        };
        $arm = function (string $k, Node $recv, int $cid) use ($nm, $magic, $miss): int {
            return $this->nameSwitch($k, $nm, 'i', function (string $p) use ($k, $recv, $magic): int {
                if ($this->hookFn(Type::obj($k), $p, 'get') !== '') {
                    return $this->hookedIsset($recv, $k, $p);
                }
                $g = $this->propKeyOf($k, $p, '__isset');
                if (\str_starts_with($g, 'magic:')) {
                    return $magic($k, $recv);
                }
                if (\str_starts_with($g, 'vis:') || $g === 'none') {
                    return $this->kInt(0);
                }
                return $this->propIsset(new PropertyAccess_($recv, $p, Type::cell()));
            }, fn(): int => $miss($k, $recv));
        };
        $d = $this->f->newVreg();
        $jn = $this->f->newBlock();
        $this->dynEnumIsset($c, $nm, $d, $jn);
        $resid = null;
        if ($this->ptabOn()) {
            // a shared helper: the property-name table serves every class but those that keep their arms (LowerPtab)
            $all = [];
            foreach ($this->ct->classes as $k => $_) {
                if ($this->cellArmClass((string)$k) && ($base === '' || $this->ct->isA((string)$k, $base))) {
                    $all[] = (string)$k;
                }
            }
            $resid = \array_values(\array_filter($all, fn(string $k): bool => $this->ptabResidual($k)));
            $tab = \array_values(\array_diff($all, $resid));
            if ($tab === []) {
                $resid = null;
            } else {
                $obj = $this->f->newBlock();
                $non = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT)], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $non->id, $obj->id));
                $this->start($non);
                $this->emit(new LirOp('const', $d, [], 0));
                $this->br($jn);
                $this->start($obj);
                $resB = $this->f->newBlock();
                $this->ptabSplit($c, $resid, $resB);
                $missKey = fn(string $k): string => $this->ct->methodFn($k, '__isset') !== '' ? 'isset:' . $this->ct->methodFn($k, '__isset') : ($this->ct->classes[$k]->hasBag ? 'bag' : 'none');
                // the arms left: the residual classes, and the code rows of the others (LowerPtab::ptabCodeRow)
                $this->ptabNameOnly = $this->ptabCodeNames($tab);
                $this->dynIssetTab($c, $nm, $this->bindCellRecv($c), $tab, fn(string $k, Node $recv, int $cid): int => $miss($k, $recv), $missKey, $d, $jn, $this->ptabNameOnly === [] ? null : $resB);
                $resid = \array_merge($resid, \array_keys($this->ptabNameOnly));
                if ($resid !== []) {
                    $this->start($resB);
                }
            }
        }
        if ($resid !== []) {
            $this->ptabOnly = $resid;
            $this->emit(new LirOp('mov', $d, [$this->cellObjSwitch($c, 'i', fn(string $k): string => $k, $arm, fn(): int => $this->kInt(0), '', $base)]));
            $this->ptabOnly = null;
            $this->ptabNameOnly = null;
            $this->br($jn);
        }
        $this->start($jn);
        $this->truncTmp($mark);
        if ($nmFresh) {
            $this->release($nm);
        }
        if ($owned) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /**
     * `isset($e->name)` / `->value` of an enum case in cell `$c` (an enum need not be a class of the table): true into `$d`
     * and on to `$join` when the name is one the case's enum has; any other receiver or name falls through.
     */
    private function dynEnumIsset(int $c, int $nm, int $d, LirBlock $join): void
    {
        $obj = $this->f->newBlock();
        $rest = $this->f->newBlock();
        $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'eq', $obj->id, $rest->id));
        $this->start($obj);
        $cid = $this->cellCid($c);
        foreach (['name', 'value'] as $ep) {
            $isEp = $this->f->newBlock();
            $aft = $this->f->newBlock();
            $this->strIsLitBytes($nm, $ep, $isEp, $aft);
            $this->start($isEp);
            foreach (self::$enumDefs as $en) {
                if ($ep === 'name' || $en->backing !== '') {
                    $hit = $this->f->newBlock();
                    $next = $this->f->newBlock();
                    $this->emit(new LirOp('cbr', -1, [$cid, $this->kInt($en->classId)], 0, false, '', 'eq', $hit->id, $next->id));
                    $this->start($hit);
                    $this->emit(new LirOp('const', $d, [], 1));
                    $this->br($join);
                    $this->start($next);
                }
            }
            $this->br($aft);
            $this->start($aft);
        }
        $this->br($rest);
        $this->start($rest);
    }

    /** `isset` of a slot-less property with a get hook: the hook runs, a non-null result is set. */
    private function hookedIsset(Node $recv, string $k, string $p): int
    {
        $fn = $this->hookFn(Type::obj($k), $p, 'get');
        $rt = $this->callee($fn)->returnType;
        $rk = self::kind($rt);
        $v = $this->expr(new PropertyAccess_($recv, $p, $rt));
        $d = $this->f->newVreg();
        if ($rk === 'c') {
            $this->emit(new LirOp('cset', $d, [$v, $this->kInt(MemoryAbi::CELL_NULL)], 0, false, '', 'ne'));
            $this->cellDrop($v);
        } elseif ($rk === 'o') {
            $this->emit(new LirOp('cset', $d, [$v], 0, true, '', 'ne'));
            $this->objRelease($v);
        } elseif ($rk === 's') {
            $this->emit(new LirOp('cset', $d, [$v, $this->nullStr()], 0, false, '', 'ne'));
            $this->release($v);
        } elseif ($rk === 'i' || $rk === 'f') {
            $this->emit(new LirOp('const', $d, [], 1));
        } elseif ($rk === 'a') {
            // (an array is never null; the hook's +1 is released)
            $this->emit(new LirOp('const', $d, [], 1));
            $this->arrRelease($v);
        } else {
            $this->reject('isset of a hooked property returning ' . $rt->toString(), $k);
        }
        return $d;
    }

    /** php's "Undefined property: C::$name" for a runtime name (a warning in php), cold. */
    private function raiseUndefined(int $cid, int $nm): void
    {
        $this->raiseOut($cid, $this->lit('Undefined property: '), $this->lit('::$'), $nm);
    }

    /**
     * `$o->$name = v`, name first as {@see dynReadByName}: the name against each literal the receiver's classes declare,
     * then per name one arm per group of classes that store it alike ({@see storeSig}: the same slot, type, init bit;
     * an inherited slot is one arm for the whole hierarchy). A name a class does not declare: its `__set(name)`, the
     * bag (deprecated in php, created), or php's Error. A class switch with each class's name switch inline grew with
     * classes × properties: a rebound closure's `$this->$k = v` over the throwables of a mysqli program was 290 000 ops.
     */
    private function dynPropStore(\Compile\Mir\StoreDynProp_ $n): int
    {
        if (NativeLib::$building) {
            if ($n->value instanceof \Compile\Mir\RefCell_) {
                $this->libraryRefuse($this->fn, 'a reference stored into a property named at run time');
            }
            $t = self::kind($n->type) === '' ? Type::cell() : $n->type;
            return $this->held($this->importCall('ds', '', [$n->object, $n->name, self::under($n->value)], [], $t, $n, $this->scopeClass()), $t);
        }
        if (self::throwsRecv($n->object)) {
            $this->expr($n->object);
            return $this->kInt(0);
        }
        $h = self::$dynOut[\spl_object_id($n)] ?? '';
        if ($h !== '' && !$this->anyVis && isset($this->callees[$h])) {
            // a statement the shared helper of this function's shape lowers ({@see outlineDynStores}): receiver, name, value, then the call
            $rs = $n->value instanceof \Compile\Mir\RefCell_ ? $n->value->refSource : null;
            $call = new \Compile\Mir\Call($h, $n->value instanceof \Compile\Mir\NullConst ? [$n->object, $n->name] : ($rs instanceof \Compile\Mir\ArrayAccess_ ? [$n->object, $n->name, $rs->array, $rs->index] : [$n->object, $n->name, $rs instanceof \Compile\Mir\LoadLocal ? $rs : $n->value]), Type::void());
            $call->line = $n->line;
            $this->expr($call);
            return $this->kInt(0);
        }
        $rk = self::kind($n->type);
        if ($rk === '') {
            $rk = 'i';
        }
        $mark = \count($this->tmpV);
        $any = $this->anyVis;
        $this->anyVis = $any || $this->reboundThis($n->object);
        // php's order: the receiver, the name, then the value, and only then the receiver check
        [$c, $owned, $base] = $this->dynRecv($n->object, '', false);
        [$nm, $nmFresh] = $this->dynName($n->name);
        [$hv, $vRel, $vk] = $this->hoistStoreValue($n->value);
        if ($hv !== $n->value) {
            $n = clone $n;
            $n->value = $hv;
        }
        $d = $this->cellJoinVreg($rk);
        $join = $this->f->newBlock();
        $t = $this->aluK('asri', $c, MemoryAbi::CELL_TAG_SHIFT);
        $bad = $this->f->newBlock();
        $ok = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_OBJ) >> MemoryAbi::CELL_TAG_SHIFT, true, '', 'ne', $bad->id, $ok->id));
        $saved = $this->enterCold($bad);
        $this->raiseAssignOn($nm, [$c, 'v']);
        $this->cur = $saved;
        $this->start($ok);
        if (self::kind($n->object->type) === 'o' && self::mayBeNull($n->object)) {
            // a typed `?C` receiver boxed as an object word: its null is a zero payload
            $nul = $this->f->newBlock();
            $live = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('andi', $c, MemoryAbi::CELL_PAYLOAD_MASK)], 0, true, '', 'eq', $nul->id, $live->id));
            $saved = $this->enterCold($nul);
            $this->raiseAssignOn($nm, [$this->lit('null'), 's']);
            $this->cur = $saved;
            $this->start($live);
        }
        $name = $this->bindCellRecv($c);
        /** @var string[] $classes */
        $classes = [];
        /** @var array<string, array<string, string>> $slots class → display name → its property */
        $slots = [];
        /** @var array<string, bool> $names */
        $names = [];
        foreach ($this->ct->classes as $k => $cd) {
            $k = (string)$k;
            if (!$this->cellArmClass($k) || ($base !== '' && !$this->ct->isA($k, $base)) || ($this->fn === '__mc_unser_set' && !$this->unserCode($k, null))) {
                // (unserialize's tail: only the classes its store table leaves to code, {@see LowerUnser})
                continue;
            }
            $classes[] = $k;
            $slots[$k] = [];
            foreach ($cd->propertyNames as $prop) {
                if (isset($cd->virtualProps[$prop]) && ($cd->propHooks[$prop] ?? []) === []) {
                    continue;
                }
                $dn = $cd->propDisplayName($prop);
                if (!isset($slots[$k][$dn])) {
                    $slots[$k][$dn] = $prop;
                    $names[$dn] = true;
                }
            }
        }
        if ($classes === []) {
            $this->emit(new LirOp('trap'));
        } else {
            $miss = function (string $k, Node $recv, int $cid) use ($n, $nm, $rk): int {
                $cd = $this->ct->classes[$k];
                // (unserialize creates the property: php never calls __set there)
                $set = $this->fn === '__mc_unser_set' ? '' : $this->ct->methodFn($k, '__set');
                if ($set !== '') {
                    // an undeclared name: php's __set with it
                    $sp = new StoreProperty($recv, '', $n->value, $n->type);
                    $sp->line = $n->line;
                    $this->magicSet($sp, $set, true, $this->strLocal($nm));
                    return $this->cellZero($rk);
                }
                if (!$cd->hasBag) {
                    $ro = $this->readonlyChain($k);
                    $parts = [[$this->lit($ro ? 'Cannot create dynamic property ' : 'Creation of dynamic property '), 's'], [$cid, 'n'], [$this->lit('::$'), 's'], [$nm, 's']];
                    if (!$ro) {
                        $parts[] = [$this->lit(' is deprecated'), 's'];
                    }
                    $this->raiseParts('Error', $parts);
                    $this->start($this->f->newBlock());
                    return $this->cellZero($rk);
                }
                $c = $this->cellElemWord($n->value);
                $o = $this->expr($recv);
                [$v, $res] = $this->bagStoreWord($o, $nm, $n->value, $c);
                $this->late[self::BAGSLOT] = true;
                $this->late[self::BAG_SET] = true;
                $this->call(self::BAG_SET, [$o, $nm, $v], '');
                $this->checkExc($this->stmtLive);
                $r = $this->assignResult($n->value, $res);
                return ($rk === 'f') !== $this->isFloatVreg($r) ? $this->cellZero($rk) : $r;
            };
            $missKey = function (string $k): string {
                $set = $this->fn === '__mc_unser_set' ? '' : $this->ct->methodFn($k, '__set');
                return $set !== '' ? 'set:' . $set : ($this->ct->classes[$k]->hasBag ? 'bag' : ($this->readonlyChain($k) ? 'ro' : 'none'));
            };
            if ($this->ptabStoreOn($n)) {
                // a shared helper: the property-name table stores into every class but those that keep their arms (LowerPtab);
                // the arms left: those classes, and the code / readonly rows of the others
                $resid = \array_values(\array_filter($classes, fn(string $k): bool => $this->ptabResidual($k)));
                $tab = \array_values(\array_diff($classes, $resid));
                if ($tab !== []) {
                    $resB = $this->f->newBlock();
                    $this->ptabSplit($c, $resid, $resB);
                    $this->dynStoreTab($n, $c, $nm, $name, $tab, $miss, $missKey, $rk, $d, $join, $resB);
                    $this->start($resB);
                    $classes = $resid;
                    $names = [];
                    foreach ($tab as $k) {
                        $own = [];
                        foreach ($this->ptabSlots($k) as $dn => $ss) {
                            foreach ($ss as $p) {
                                if (isset($slots[$k][$dn]) && $this->ptabStoreRowCode($k, $p)) {
                                    $own[$dn] = $slots[$k][$dn];
                                }
                            }
                        }
                        if ($own !== []) {
                            $classes[] = $k;
                            $slots[$k] = $own;
                        }
                    }
                    foreach ($classes as $k) {
                        foreach ($slots[$k] as $dn => $_) {
                            $names[(string)$dn] = true;
                        }
                    }
                }
            }
            /** @var array<string, LirBlock> $hit */
            $hit = [];
            foreach ($names as $dn => $_) {
                $dn = (string)$dn;
                $hit[$dn] = $this->f->newBlock();
                $next = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$nm, $this->lit($dn)], 0, false, '', 'eq', $hit[$dn]->id, $next->id));
                $this->start($next);
            }
            $missB = $this->f->newBlock();
            $left = \count($names);
            if ($left === 0) {
                $this->br($missB);
            }
            foreach ($names as $dn => $_) {
                $dn = (string)$dn;
                $next = --$left === 0 ? $missB : $this->f->newBlock();
                $this->strIsLitBytes($nm, $dn, $hit[$dn], $next);
                if ($left > 0) {
                    $this->start($next);
                }
            }
            $this->start($missB);
            /** @var array<string, string[]> $groups */
            $groups = [];
            foreach ($classes as $k) {
                $groups[$missKey($k)][] = $k;
            }
            $this->cidSwitch($groups, $this->cellCid($c), $name, $miss, $rk, $d, $join);
            foreach ($names as $dn => $_) {
                $dn = (string)$dn;
                $this->start($hit[$dn]);
                $groups = [];
                $lacking = false;
                foreach ($classes as $k) {
                    if (isset($slots[$k][$dn])) {
                        $groups[$this->storeSig($k, $slots[$k][$dn])][] = $k;
                    } else {
                        $lacking = true;
                    }
                }
                $arm = function (string $k, Node $recv, int $cid) use ($n, $slots, $dn, $rk): int {
                    $p = $slots[$k][$dn];
                    $sp = new StoreProperty($n->object, $p, $n->value, $n->type);
                    $sp->line = $n->line;
                    return $this->cellStoreArm($k, $recv, $cid, $sp, $p, $rk);
                };
                $this->cidSwitch($groups, $this->cellCid($c), $name, $arm, $rk, $d, $join, $lacking ? $missB : null);
            }
        }
        $this->start($join);
        $this->anyVis = $any;
        $this->truncTmp($mark);
        if ($vRel >= 0) {
            $this->releaseKind($vk, $vRel);
        }
        if ($nmFresh) {
            $this->release($nm);
        }
        if ($owned) {
            $this->cellDrop($c);
        }
        return $d;
    }

    /** php's `Attempt to assign property "name" on <type>` (cold). */
    /** @param array{0: int, 1: string} $on the receiver's type name: a {@see raiseParts} part */
    private function raiseAssignOn(int $nm, array $on): void
    {
        $this->raiseParts('Error', [[$this->lit('Attempt to assign property "'), 's'], [$nm, 's'], [$this->lit('" on '), 's'], $on]);
    }

    /**
     * The value of a property store on a receiver that is checked at run time, evaluated before the check and the class
     * arms (php evaluates the right-hand side first): read in each arm as a synthetic local, a fresh one held as a temp
     * until the store took its own count. A local or a constant has no effect to order and stays as it is. Returns the
     * value node to store, the vreg to release after (-1 none) and its kind. A reference (`&$x`) stays as it is: the
     * arm must see it to rebind the slot, not write through the reference the slot holds.
     * @return array{Node, int, string}
     */
    private function hoistStoreValue(Node $value): array
    {
        $u = self::under($value);
        $k = self::kind($u->type);
        if ($k === '' || $u instanceof \Compile\Mir\RefCell_ || $u instanceof \Compile\Mir\LoadLocal || $u instanceof \Compile\Mir\IntConst || $u instanceof \Compile\Mir\StringConst
            || $u instanceof \Compile\Mir\FloatConst || $u instanceof \Compile\Mir\BoolConst || $u instanceof \Compile\Mir\NullConst) {
            return [$value, -1, ''];
        }
        $v = $this->expr($u);
        $rel = -1;
        if ($this->holdIfFresh($u, $v)) {
            $rel = $v;
        } elseif ($k === 'c' && $this->cellOwned($u)) {
            $this->pushTmp($v, 'c');
            $rel = $v;
        }
        $tmp = "\0dval" . (string)$this->nCellRecv++;
        $this->locals[$tmp] = $v;
        $this->localKind[$tmp] = $k;
        $load = new \Compile\Mir\LoadLocal($tmp, $u->type);
        if ($value instanceof \Compile\Mir\Box_) {
            $b = clone $value;
            $b->value = $load;
            return [$b, $rel, $k];
        }
        return [$load, $rel, $k];
    }

    /**
     * What a store of `$prop` through class `$k` lowers to ({@see cellStoreArm}): equal for two classes when one arm
     * serves both — the same declared slot, slot type, declared hint, init bit and (for a typed slot, whose Errors name it) declaring class; a magic or
     * undeclared name likewise ({@see propKeyOf}). A readonly, hooked, typed-reference or lazy slot, an inaccessible
     * one and an enum keep their class.
     */
    private function storeSig(string $k, string $prop): string
    {
        if (self::enumOf(Type::obj($k)) !== null) {
            return 'enum:' . $k;
        }
        $g = $this->propKeyOf($k, $prop, '__set');
        if (!\str_starts_with($g, 'slot:')) {
            return $g === 'none' ? 'none:' . ($this->readonlyChain($k) ? '1' : '0') : $g;
        }
        $cd = $this->ct->classes[$k];
        $meta = $cd->propertyMeta[$prop] ?? null;
        $ro = false;
        for ($x = $k; $x !== '' && $this->ct->has($x); $x = $this->ct->classes[$x]->parent) {
            $ro = $ro || ($this->ct->classes[$x]->propertyReadonly[$prop] ?? false);
        }
        if ($meta === null || $ro || $cd->isReadonlyClass || ($cd->propHooks[$prop] ?? []) !== [] || isset(Program::$tref[$k . '::' . $prop])) {
            return $g;
        }
        // (a lazy ghost's holder: the store starts the initializer when the slot's bit is clear ({@see lazyInit}), a function of the bit the sig already holds and of whether it is tracked)
        return 'slot:' . (string)$cd->propertyOffset($prop) . ':' . (string)$cd->initMapOffset . ':' . (string)$cd->initMapBit($prop)
            . ':' . $this->slotType($k, $prop)->toString() . ':' . $meta->typeHint . ':' . ($meta->allowsNull() ? '1' : '0')
            . ':' . ($meta->typeHint === '' ? '' : $meta->declaringClass) . ':' . $cd->propDisplayName($prop)
            . (isset(ClassTable::$lazyHolders[$k]) ? ':lz' . ($cd->initChecked($prop) ? '1' : '0') : '');
    }
    /** `__mir_obj_bag($o)`: the object's bag, +1 (0 = none / empty). */
    private function objBag(Node $a): int
    {
        $p = $this->objOperand($a);
        $this->late[self::BAGSLOT] = true;
        $s = $this->call(self::BAGSLOT, [$p], 'i');
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], 0));
        $go = $this->f->newBlock();
        $join = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$s], 0, true, '', 'eq', $join->id, $go->id));
        $this->start($go);
        $this->emit(new LirOp('ld', $d, [$s], 0));
        $this->call(ArrayRuntime::RETAIN, [$d], '');
        $this->start($join);
        $this->dropOperand($a, $p);
        return $d;
    }

    public const SCOPE_VIEW = '__nat_obj_scope_view';

    /**
     * The properties `foreach` walks over plain object `$obj` (not Traversable): its `(array)` view, fresh; with
     * non-public properties the view filtered to what the loop's scope sees, keys unmangled (`__nat_obj_scope_view`).
     * A hooked property is read through its get hook (the hooked view). Refused: candidates the scope sees protected members of
     * differently.
     */
    private function objPropsView(Node $obj): int
    {
        $cands = $this->ct->concreteOf($obj->type) ?? [];
        if ($cands === []) {
            $this->reject('foreach over object', $obj->type->toString());
        }
        $scope = $this->fnClass();
        $hidden = false;
        /** @var array<string, bool> $prot */
        $prot = [];
        foreach ($cands as $c) {
            $cd = $this->ct->classes[$c] ?? null;
            if ($cd === null) {
                $this->reject('foreach over object', $obj->type->toString());
            }
            foreach ($cd->propertyNames as $prop) {
                $vis = $cd->propertyMeta[$prop]->visibility ?? '';
                if ($vis !== '' && $vis !== 'public') {
                    $hidden = true;
                }
            }
            $prot[$scope !== '' && ($this->ct->isA($c, $scope) || $this->ct->isA($scope, $c)) ? '1' : '0'] = true;
        }
        $view = new \Compile\Mir\Cast('array', $obj, Type::assoc(Type::string_(), Type::cell()));
        // php's walk reads a hooked property through its get hook ({@see LowerObjects::hookCell})
        $this->hookedCast = $view;
        if (!$hidden) {
            return $this->arrayView($view);
        }
        if (\count($prot) > 1 || !isset($this->callees[self::SCOPE_VIEW])) {
            $this->reject('foreach over an object with non-public properties', $obj->type->toString());
        }
        $sn = $scope === '' ? '' : \ltrim($this->ct->classes[$scope]->display(), '\\');
        $call = new \Compile\Mir\Call(self::SCOPE_VIEW, [$view, new \Compile\Mir\StringConst($sn, Type::string_()),
            new \Compile\Mir\BoolConst(isset($prot['1']), Type::bool_())], Type::assoc(Type::string_(), Type::cell()));
        $call->line = $obj->line;
        return $this->userCall($call);
    }

    /** @return LirFunc[] the bag helpers the lowered code asked for */
    private function bagFunctions(): array
    {
        $out = [];
        if (isset($this->late[self::BAGSLOT])) {
            $out[] = $this->bagSlotFunction();
        }
        if (isset($this->late[self::BAG_GET])) {
            $out[] = $this->bagGetFunction();
        }
        if (isset($this->late[self::BAG_SET])) {
            $out[] = $this->bagSetFunction();
        }
        if (isset($this->late[self::BAG_UNSET])) {
            $out[] = $this->bagUnsetFunction();
        }
        if (isset($this->late[self::TOBAG])) {
            $b = new LirBuilder(self::TOBAG);
            $a = $b->param();
            $keep = $b->block();
            $chk = $b->block();
            $box = $b->block();
            $b->cbr('eq', $a, 0, true, $keep, $chk);
            $b->at($chk);
            $h = $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
            $b->cbr('eq', $h, $b->k(MemoryAbi::ARRAY_ELEM_HINT_CELL), false, $keep, $box);
            $b->at($keep);
            $b->ret($a);
            $b->at($box);
            $r = $b->call(ArrayRuntime::CELLIFY, [$a]);
            $exc = $b->block();
            $ok = $b->block();
            $b->chkexc($exc, $ok);
            $b->at($exc);
            $b->ret($b->k(0));
            $b->at($ok);
            $b->ret($r);
            $out[] = $b->f;
        }
        return $out;
    }

    /** Drop cell `$c` in a bag helper: a destructor may throw, the exception is left pending for the caller. */
    private function dropB(LirBuilder $b, int $c): void
    {
        $b->call(CellRuntime::DROP, [$c], false);
        $exc = $b->block();
        $ok = $b->block();
        $b->chkexc($exc, $ok);
        $b->at($exc);
        $b->ret();
        $b->at($ok);
    }

    /** {@see BAGSLOT}`(p)` → the address of `p`'s bag word, 0 when its class has none. */
    private function bagSlotFunction(): LirFunc
    {
        $b = new LirBuilder(self::BAGSLOT);
        $p = $b->param();
        $cid = $b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET);
        foreach ($this->usedClasses as $c => $_) {
            $cd = $this->ct->classes[$c];
            if (!$cd->hasBag) {
                continue;
            }
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $cid, $b->k($cd->classId), false, $y, $n);
            $b->at($y);
            $b->ret($b->addi($p, $cd->bagOffset()));
            $b->at($n);
        }
        $b->ret($b->k(0));
        return $b->f;
    }

    /** {@see BAG_GET}`(p, k)` → the cell under key `k` of `p`'s bag (borrowed), 0 when absent. */
    private function bagGetFunction(): LirFunc
    {
        $b = new LirBuilder(self::BAG_GET);
        $p = $b->param();
        $k = $b->param();
        $s = $b->call(self::BAGSLOT, [$p]);
        $miss = $b->block();
        $has = $b->block();
        $b->cbr('eq', $s, 0, true, $miss, $has);
        $b->at($has);
        $e = $b->call(ArrayRuntime::LOOKUP_S, [$b->ld($s, 0), $k]);
        $hit = $b->block();
        $b->cbr('eq', $e, 0, true, $miss, $hit);
        $b->at($hit);
        $b->ret($b->ld($e, 0));
        $b->at($miss);
        $b->ret($b->k(0));
        return $b->f;
    }

    /** {@see BAG_SET}`(p, k, v)`: owned cell `v` under key `k` (the bag separated first; a replaced cell dropped after). */
    private function bagSetFunction(): LirFunc
    {
        $b = new LirBuilder(self::BAG_SET);
        $p = $b->param();
        $k = $b->param();
        $v = $b->param();
        $s = $b->call(self::BAGSLOT, [$p]);
        $none = $b->block();
        $has = $b->block();
        $b->cbr('eq', $s, 0, true, $none, $has);
        $b->at($none);
        $this->dropB($b, $v);
        $b->ret();
        $b->at($has);
        $a = $b->call(ArrayRuntime::COW, [$b->ld($s, 0)]);
        $b->st($a, $s, 0);
        $e = $b->call(ArrayRuntime::LOOKUP_S, [$a, $k]);
        $repl = $b->block();
        $add = $b->block();
        $b->cbr('eq', $e, 0, true, $add, $repl);
        $b->at($repl);
        $old = $b->ld($e, 0);
        if (Program::$refCells) {
            // a property bound by reference (`$o->$k = &$x`): the store writes through the box — unless the value is a
            // REF itself, a new binding (`$o->$k = &$z` after `&$y`), which replaces the old one
            $thru = $b->block();
            $plain = $b->block();
            $chk = $b->block();
            $vt = $b->f->newVreg();
            $b->emit(new LirOp('asri', $vt, [$v], MemoryAbi::CELL_TAG_SHIFT));
            $b->cbr('eq', $vt, MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_REF) >> MemoryAbi::CELL_TAG_SHIFT, true, $plain, $chk);
            $b->at($chk);
            $tg = $b->f->newVreg();
            $b->emit(new LirOp('asri', $tg, [$old], MemoryAbi::CELL_TAG_SHIFT));
            $b->cbr('eq', $tg, MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_REF) >> MemoryAbi::CELL_TAG_SHIFT, true, $thru, $plain);
            $b->at($thru);
            $box = $b->op('and', $old, $b->k(MemoryAbi::CELL_PAYLOAD_MASK));
            $ov = RefRuntime::load($b, $box);
            RefRuntime::store($b, $v, $box);
            $this->dropB($b, $ov);
            $b->ret();
            $b->at($plain);
        }
        $b->st($v, $e, 0);
        $this->dropB($b, $old);
        $b->ret();
        $b->at($add);
        $a2 = $b->call(ArrayRuntime::SET_S, [$a, $k, $v]);
        $this->stampB($b, $a2, MemoryAbi::ARRAY_ELEM_HINT_CELL);
        $b->st($a2, $s, 0);
        $b->ret();
        return $b->f;
    }

    /** {@see BAG_UNSET}`(p, k)`: key `k` removed from `p`'s bag, its cell dropped. */
    private function bagUnsetFunction(): LirFunc
    {
        $b = new LirBuilder(self::BAG_UNSET);
        $p = $b->param();
        $k = $b->param();
        $s = $b->call(self::BAGSLOT, [$p]);
        $done = $b->block();
        $has = $b->block();
        $b->cbr('eq', $s, 0, true, $done, $has);
        $b->at($has);
        $a0 = $b->ld($s, 0);
        $some = $b->block();
        $b->cbr('eq', $a0, 0, true, $done, $some);
        $b->at($some);
        $a = $b->call(ArrayRuntime::COW, [$a0]);
        $b->st($a, $s, 0);
        $e = $b->call(ArrayRuntime::LOOKUP_S, [$a, $k]);
        $hit = $b->block();
        $b->cbr('eq', $e, 0, true, $done, $hit);
        $b->at($hit);
        $old = $b->ld($e, 0);
        $b->st($b->call(ArrayRuntime::UNSET_S, [$a, $k]), $s, 0);
        $this->dropB($b, $old);
        $b->br($done);
        $b->at($done);
        $b->ret();
        return $b->f;
    }
}
