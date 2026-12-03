<?php

namespace Compile\Native;

use Compile\Mir\ArrayAccess_;
use Compile\Mir\Block;
use Compile\Mir\Call;
use Compile\Mir\FunctionDef;
use Compile\Mir\IntConst;
use Compile\Mir\Isset_;
use Compile\Mir\LoadLocal;
use Compile\Mir\Node;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\Param;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StoreElement;
use Compile\Mir\Type;
use Compile\Mir\Unset_;

/**
 * Out-of-line class switches for member access on a cell receiver (class-tables.md phase 3, stdlib.md §83). The inline
 * switch of {@see LowerCellObjects} holds one arm per group of classes at EVERY site; here an operation whose arms need
 * nothing of the site but its operands is cut into one helper per (operation, member, operand types, scope) of the whole
 * program, lowered once from the same code (the helper's body is the original node over its parameters, the object test of
 * an ArrayAccess fork stays at the site), and a site becomes a call: a site no longer depends on the program's class set.
 * The helper answers an OWNED cell (the site holds it, {@see holdCellResult}); an exception it raises or lets through is the
 * site's: a trace hop whose caller-written entry is renamed by the call it makes, an internal body for the caller's pad.
 * The names are hashes of the key (the shared-generics rule: no counters), the demand comes from a MIR scan before the
 * lowering workers fork, a site whose helper does not exist keeps the inline switch.
 * Kinds: `g` / `x` an ArrayAccess object's offsetGet / offsetExists over an offset type; `r` a property read (quiet under
 * `??` / isset), `i` isset and `u` unset of a property.
 */
trait LowerCellShare
{
    /** @var array<string, CellHelperSpec> helper name → [kind, property, quiet, offset type, the function it was first wanted by] */
    private static array $cellHelpers = [];

    /** @var array<string, CellHelperSpec> the demand {@see cellShareScan} collects during {@see outlineDynStores}'s walk */
    private static array $cellWant = [];

    /** @var array<string, bool> a property name some class declares non-public (a helper of it is per scope) */
    private static array $cellNonPublic = [];

    /** @var array<int, bool> `spl_object_id` of a property read under `??` / isset: lowered quietly */
    private static array $cellQuiet = [];

    /** @var array<int, string> `spl_object_id` of a property node that is an isset (`i`) or unset (`u`) target, not a read */
    private static array $cellProbe = [];

    /** Lowering a cell helper's body: its parameter is already an object cell, and its arms stay inline. */
    private bool $inCellHelper = false;

    /** @param array<string, mixed> $classes */
    private static function cellShareBegin(array $classes): void
    {
        self::$cellWant = [];
        self::$cellQuiet = [];
        self::$cellProbe = [];
        self::$cellNonPublic = [];
        foreach ($classes as $cd) {
            foreach ($cd->propertyMeta as $slot => $meta) {
                if ($meta->visibility !== 'public') {
                    self::$cellNonPublic[(string)$slot] = true;
                    self::$cellNonPublic[$meta->name] = true;
                }
            }
        }
    }

    /**
     * Record the cell-share demand of node `$n` (of function `$fd`, scope `$scope` / name stem `$pre` from
     * {@see dynScope}) into {@see $cellWant}: the ArrayAccess object arm of an element read / isset / `??` over a cell base,
     * and the property reads / isset / unset over a cell receiver.
     */
    private static function cellShareScan(Node $n, FunctionDef $fd, string $scope, string $pre): void
    {
        if ($n instanceof NullCoalesce_) {
            self::cellQuietChain($n->left);
        } elseif ($n instanceof Isset_) {
            foreach ($n->targets as $t) {
                if ($t instanceof PropertyAccess_) {
                    self::$cellProbe[\spl_object_id($t)] = 'i';
                    self::cellQuietChain($t->object);
                } elseif ($t instanceof ArrayAccess_) {
                    self::cellQuietChain($t->array);
                }
            }
        }
        if ($n instanceof Unset_) {
            foreach ($n->targets as $t) {
                if ($t instanceof PropertyAccess_) {
                    self::$cellProbe[\spl_object_id($t)] = 'u';
                } elseif ($t instanceof ArrayAccess_ && self::kind($t->array->type) === 'c') {
                    $ix = IntConst::asWritten($t->index);
                    if ($ix->kind !== Node::KIND_NULL_CONST && self::kind($ix->type) !== '') {
                        self::$cellWant[self::cellHelperName('n', '', false, $ix->type, '')] = new CellHelperSpec('n', '', false, $ix->type, $fd->name, null);
                    }
                }
            }
        }
        if ($n instanceof ArrayAccess_ && self::kind($n->array->type) === 'c') {
            $ix = IntConst::asWritten($n->index);
            if ($ix->kind !== Node::KIND_NULL_CONST && self::kind($ix->type) !== '') {
                foreach (['g', 'x'] as $k) {
                    self::$cellWant[self::cellHelperName($k, '', false, $ix->type, '')] = new CellHelperSpec($k, '', false, $ix->type, $fd->name, null);
                }
            }
            return;
        }
        if ($n instanceof Call && ($n->function === 'count' || $n->function === 'sizeof') && \count($n->args) === 1 && self::kind($n->args[0]->type) === 'c') {
            self::$cellWant[self::cellHelperName('c', 'count', false, null, '')] = new CellHelperSpec('c', 'count', false, null, $fd->name, null);
            return;
        }
        if ($n instanceof StoreElement && self::kind($n->array->type) === 'c') {
            $ix = IntConst::asWritten($n->index);
            $it = $ix->kind === Node::KIND_NULL_CONST ? null : $ix->type;
            if ($it === null || self::kind($it) !== '') {
                foreach ([Type::cell(), $n->value->type] as $vt) {
                    if (self::kind($vt) !== '') {
                        self::$cellWant[self::cellHelperName('o', $vt->toString(), false, $it, '')] = new CellHelperSpec('o', '', false, $it, $fd->name, $vt);
                    }
                }
            }
            return;
        }
        if (!($n instanceof PropertyAccess_) || self::kind($n->object->type) !== 'c' || $scope === '') {
            return;
        }
        if ($n->object instanceof LoadLocal && $n->object->name === 'this' && isset(self::$rebound[$fd->name])) {
            return;
        }
        $key = isset(self::$cellNonPublic[$n->property]) ? $scope : '';
        $stem = $key === '' ? '__cell' : \substr($pre, 0, -4) . 'cell';
        $k = self::$cellProbe[\spl_object_id($n)] ?? 'r';
        if ($k === 'r') {
            // a property read keeps its inline switch: the owned result a helper hands back is a frame-held slot, which a
            // fiber abandoned while suspended never drops (leak_fiber), where the inline string read is a borrow
            return;
        }
        $q = false;
        self::$cellWant[self::cellHelperName($k, $n->property, $q, null, $key, $stem)] = new CellHelperSpec($k, $n->property, $q, null, $fd->name, null);
    }

    /** Mark the property reads of a `??` left / isset target chain: they are lowered with {@see $quietProp}. */
    private static function cellQuietChain(Node $n): void
    {
        while ($n instanceof PropertyAccess_ || $n instanceof ArrayAccess_) {
            self::$cellQuiet[\spl_object_id($n)] = true;
            $n = $n instanceof PropertyAccess_ ? $n->object : $n->array;
        }
    }

    private static function cellHelperName(string $k, string $prop, bool $quiet, ?Type $ix, string $scope, string $stem = '__cell'): string
    {
        return $stem . ($k === 'g' || $k === 'x' || $k === 'n' || $k === 'o' ? 'aa' : ($k === 'c' ? 'mc' : 'p')) . '_' . $k . ($quiet ? 'q' : '') . '_'
            . \substr(\md5($prop . '|' . ($ix === null ? '' : $ix->toString()) . '|' . $scope), 0, 12);
    }

    /**
     * Build the helpers {@see $cellWant} asks for; they ride with the user functions.
     * @param FunctionDef[] $fns
     * @return FunctionDef[]
     */
    private static function cellShareBuild(array $fns): array
    {
        self::$cellHelpers = [];
        $want = self::$cellWant;
        \ksort($want);
        foreach ($want as $h => $sp) {
            $k = $sp->kind;
            $t = $sp->ix;
            $cell = Type::cell();
            $p = [new Param('o', $cell)];
            if ($t !== null) {
                $p[] = new Param('x', $t);
            }
            if ($k === 'o') {
                $p[] = new Param('v', $sp->value ?? $cell);
            }
            foreach ($p as $pp) {
                $pp->nullHinted = true;
            }
            if ($k === 'c') {
                $cn = new Call('count', [new LoadLocal('o', $cell)], Type::int_());
                $fns[] = new FunctionDef($h, $p, Type::int_(), new Block([new Return_($cn, Type::void())], Type::void()));
                self::cellRegister($h, $sp);
                continue;
            }
            if ($k === 'o') {
                $st = new StoreElement(new LoadLocal('o', $cell), $t === null ? new \Compile\Mir\NullConst(Type::null_()) : new LoadLocal('x', $t), new LoadLocal('v', $sp->value ?? $cell), Type::void());
                $hd = new FunctionDef($h, $p, Type::void(), new Block([$st], Type::void()));
                $fns[] = $hd;
                self::cellRegister($h, $sp);
                continue;
            }
            if ($t !== null) {
                $a = new ArrayAccess_(new LoadLocal('o', $cell), new LoadLocal('x', $t), $cell);
            } else {
                $a = new PropertyAccess_(new LoadLocal('o', $cell), $sp->prop, $cell);
            }
            if ($k === 'u' || $k === 'n') {
                $body = new Unset_([$a], Type::void());
                $rt = Type::void();
            } else {
                $rt = $k === 'g' || $k === 'r' ? $cell : Type::bool_();
                $body = new Return_($k === 'g' || $k === 'r' ? $a : new Isset_([$a], Type::bool_()), Type::void());
            }
            $hd = new FunctionDef($h, $p, $rt, new Block([$body], Type::void()));
            $fns[] = $hd;
            self::cellRegister($h, $sp);
        }
        \Compile\Stats::line('native cell helpers: ' . (string)\count($want));
        return $fns;
    }

    private static function cellRegister(string $h, CellHelperSpec $sp): void
    {
        self::$cellHelpers[$h] = $sp;
        // (the scope is the name's prefix; the bind flags are read by name, the key made owners of one scope agree on them)
        if (isset(self::$bound[$sp->owner])) {
            self::$bound[$h] = self::$bound[$sp->owner];
        }
        if (isset(self::$rebound[$sp->owner])) {
            self::$rebound[$h] = self::$rebound[$sp->owner];
        }
        if (isset(self::$unscoped[$sp->owner])) {
            self::$unscoped[$h] = self::$unscoped[$sp->owner];
        }
    }

    /** Can a site of helper kind `$k` run: does any class of the program implement what it calls? */
    private function cellHelperLive(string $k): bool
    {
        if ($k === 'g' || $k === 'x' || $k === 'n' || $k === 'o') {
            return $this->anyClassIs('ArrayAccess');
        }
        return $k !== 'c' || $this->anyClassIs('Countable');
    }

    /** The helper for kind `$k` the current site calls ('' = lower the switch inline here). */
    private function cellShareFor(string $k, string $prop, bool $quiet, ?Type $ix): string
    {
        if ($this->inCellHelper || $this->fd->isPrelude || StdlibSource::owns($this->fn)) {
            return '';
        }
        if ($ix !== null || $k === 'c') {
            $h = self::cellHelperName($k, $k === 'c' ? 'count' : '', false, $ix, '');
        } else {
            [$scope, $pre] = self::dynScope($this->fd, $this->ct->classes);
            if ($scope === '') {
                return '';
            }
            $key = isset(self::$cellNonPublic[$prop]) ? $scope : '';
            $h = self::cellHelperName($k, $prop, $quiet, null, $key, $key === '' ? '__cell' : \substr($pre, 0, -4) . 'cell');
        }
        return isset($this->callees[$h]) && isset(self::$cellHelpers[$h]) ? $h : '';
    }

    /** The helper for an ArrayAccess method (`offsetGet` / `offsetExists`) over offset `$ix`. */
    private function cellShareAa(string $m, Node $ix): string
    {
        $ix = IntConst::asWritten($ix);
        if ($ix->kind === Node::KIND_NULL_CONST || self::kind($ix->type) === '') {
            return '';
        }
        $k = $m === 'offsetGet' ? 'g' : ($m === 'offsetExists' ? 'x' : ($m === 'offsetUnset' ? 'n' : ''));
        return $k === '' ? '' : $this->cellShareFor($k, '', false, $ix->type);
    }

    /** The helper for `offsetSet` of value type `$vt` at offset `$ix` (null: an append). */
    private function cellShareSet(?Node $ix, Type $vt): string
    {
        if (self::kind($vt) === '') {
            return '';
        }
        $it = null;
        if ($ix !== null) {
            $ix = IntConst::asWritten($ix);
            if ($ix->kind === Node::KIND_NULL_CONST || self::kind($ix->type) === '') {
                return '';
            }
            $it = $ix->type;
        }
        if ($this->inCellHelper || $this->fd->isPrelude || StdlibSource::owns($this->fn)) {
            return '';
        }
        $h = self::cellHelperName('o', $vt->toString(), false, $it, '');
        return isset($this->callees[$h]) && isset(self::$cellHelpers[$h]) ? $h : '';
    }

    /**
     * The call of cell helper `$h` on cell `$c` and the operands `$extra` (the offset, the value): an owned cell (kinds `g`, `r`),
     * a bool (`x`, `i`) or nothing.
     * @param Node[] $extra
     */
    private function cellShareCall(string $h, int $c, int $line, array $extra = []): int
    {
        $k = self::$cellHelpers[$h]->kind;
        $args = [new LoadLocal($this->bindCellRecv($c), Type::cell())];
        foreach ($extra as $e) {
            $args[] = $e;
        }
        $call = new Call($h, $args, $k === 'g' || $k === 'r' ? Type::cell() : ($k === 'c' ? Type::int_() : ($k === 'u' || $k === 'n' || $k === 'o' ? Type::void() : Type::bool_())));
        $call->line = $line;
        return $this->expr($call);
    }
}
