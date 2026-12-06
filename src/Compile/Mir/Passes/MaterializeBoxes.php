<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\ArrayLit;
use Compile\Mir\Box_;
use Compile\Mir\ClassDef;
use Compile\Mir\FunctionDef;
use Compile\Mir\Match_;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Node;
use Compile\Mir\Return_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreProperty;
use Compile\Mir\StoreStaticProp_;
use Compile\Mir\Sub;
use Compile\Mir\Ternary;
use Compile\Mir\Type;
use Compile\Mir\Walk;

/**
 * Turn implicit boxing into explicit {@see Box_} nodes, so the ownership plan
 * decides the box instead of each backend's emitter
 * (docs/design/native/cells.md, "Implicit boxing inventory").
 *
 * Operand boxes ({@see run}, before InsertMemoryOps, so {@see OwnershipFlow}
 * plans them like any other producer): a typed int / float operand of a
 * numeric-cell `+ - *` (the runtime helper reads a cell; an int past 48 bits
 * boxes into a counted BIGINT).
 *
 * Sink boxes ({@see sinks}, called by {@see OwnershipFlow} once its flow is
 * done, which then plans {@see Box_::$retain}): a typed value kept by a cell
 * slot — `return` from a cell function, a store into a cell property, a cell
 * static property or a cell element, an entry of a cell-element literal, an arm
 * of a cell ternary / match. They change no local's ownership, only how the sink takes
 * the value, so they are placed after the flow: earlier, every producer test of
 * the flow would have to look through them. A literal is left alone (it boxes
 * to a constant word, nothing to plan). The LLVM sinks box by their own
 * representation (a vec rebuilt into cells on return, a flat box in a slot)
 * and read the typed value under the box.
 */
final class MaterializeBoxes
{
    public const NAME = 'materialize-boxes';

    public function run(Module $module): Module
    {
        foreach ($module->functions as $fn) { $this->walk($fn->body); }
        $module->markPassApplied(self::NAME);
        return $module;
    }

    private function walk(Node $n): void
    {
        foreach (Walk::children($n) as $c) { $this->walk($c); }
        $k = $n->kind;
        if ($k !== Node::KIND_ADD && $k !== Node::KIND_SUB && $k !== Node::KIND_MUL) { return; }
        if (!$n->type->isNumericCell()) { return; }
        $ws = Walk::children($n);
        if ($n->type->isNumUnion() && $ws[0]->type->isNumPure() && $ws[1]->type->isNumPure()) {
            // int / float / int|float operands: both backends read them unboxed (docs/design/numeric-union.md)
            return;
        }
        if ($k === Node::KIND_ADD) {
            $a = self::asAdd($n);
            $a->left = self::box($a->left);
            $a->right = self::box($a->right);
        } elseif ($k === Node::KIND_SUB) {
            $s = self::asSub($n);
            $s->left = self::box($s->left);
            $s->right = self::box($s->right);
        } else {
            $m = self::asMul($n);
            $m->left = self::box($m->left);
            $m->right = self::box($m->right);
        }
    }

    private static function box(Node $v): Node
    {
        $k = $v->type->kind;
        if ($k !== Type::KIND_INT && $k !== Type::KIND_FLOAT) { return $v; }
        return new Box_($v, Type::numericCell());
    }

    /**
     * Box the typed values `$fn`'s cell slots keep.
     * @param array<string, ClassDef> $classes
     */
    public static function sinks(FunctionDef $fn, array $classes): void
    {
        $rt = $fn->returnType;
        $retCell = $rt->kind === Type::KIND_CELL && !$fn->returnsByRef && !$fn->isGenerator && $fn->name !== '__main';
        self::sinksIn($fn->body, $retCell ? $rt : null, $classes);
    }

    /** @param array<string, ClassDef> $classes */
    private static function sinksIn(Node $n, ?Type $retCell, array $classes): void
    {
        foreach (Walk::children($n) as $c) { self::sinksIn($c, $retCell, $classes); }
        $k = $n->kind;
        if ($k === Node::KIND_RETURN && $retCell !== null) {
            $r = self::asReturn($n);
            if ($r->value !== null) { $r->value = self::sinkBox($r->value, $retCell); }
        } elseif ($k === Node::KIND_STORE_PROPERTY) {
            $sp = self::asStoreProperty($n);
            $ot = $sp->object->type;
            $cls = $ot->kind === Type::KIND_OBJ ? ($ot->class ?? '') : '';
            $pt = ($cls !== '' && isset($classes[$cls])) ? ($classes[$cls]->propertyTypes[$sp->property] ?? null) : null;
            if ($pt !== null && $pt->kind === Type::KIND_CELL) { $sp->value = self::sinkBox($sp->value, $pt); }
        } elseif ($k === Node::KIND_STORE_STATIC_PROP) {
            $ss = self::asStoreStaticProp($n);
            $dt = $ss->declared;
            if ($dt !== null && $dt->kind === Type::KIND_CELL) { $ss->value = self::sinkBox($ss->value, $dt); }
        } elseif ($k === Node::KIND_STORE_ELEMENT) {
            $se = self::asStoreElement($n);
            $at = $se->array->type;
            $et = $at->kind === Type::KIND_CELL ? $at : $at->element;
            if ($et !== null && $et->kind === Type::KIND_CELL) { $se->value = self::sinkBox($se->value, $et); }
        } elseif ($k === Node::KIND_ARRAY_LIT) {
            $al = self::asArrayLit($n);
            $et = $al->type->element;
            if ($et !== null && $et->kind === Type::KIND_CELL) {
                foreach ($al->elements as $el) { $el->value = self::sinkBox($el->value, $et); }
            }
        } elseif ($k === Node::KIND_TERNARY && $n->type->kind === Type::KIND_CELL) {
            // `?:` keeps its condition raw for the truth test: only a full ternary's arms box
            $t = self::asTernary($n);
            if ($t->then !== null) {
                $t->then = self::sinkBox($t->then, $n->type);
                $t->else_ = self::sinkBox($t->else_, $n->type);
            }
        } elseif ($k === Node::KIND_MATCH && $n->type->kind === Type::KIND_CELL) {
            foreach (self::asMatch($n)->arms as $arm) {
                $bk = $arm->body->kind;
                if ($bk !== Node::KIND_BLOCK && $bk !== Node::KIND_THROW) { $arm->body = self::sinkBox($arm->body, $n->type); }
            }
        }
    }

    private static function sinkBox(Node $v, Type $sink): Node
    {
        $vk = $v->kind;
        if ($vk === Node::KIND_INT_CONST || $vk === Node::KIND_FLOAT_CONST || $vk === Node::KIND_STRING_CONST
            || $vk === Node::KIND_BOOL_CONST || $vk === Node::KIND_NULL_CONST
            || $vk === Node::KIND_REF_CELL || $vk === Node::KIND_REF_ADDR || $vk === Node::KIND_REF_ALIAS || $vk === Node::KIND_REF_BIND) {
            // a reference rebinds the slot (references.md), it is not a value to box
            return $v;
        }
        $k = $v->type->kind;
        if ($k !== Type::KIND_INT && $k !== Type::KIND_FLOAT && $k !== Type::KIND_BOOL && $k !== Type::KIND_STRING
            && $k !== Type::KIND_ARRAY && $k !== Type::KIND_OBJ && $k !== Type::KIND_UNION) {
            return $v;
        }
        return new Box_($v, $sink);
    }

    /** The typed value under a materialized box, else the node itself. */
    public static function unboxed(Node $n): Node
    {
        return $n->kind === Node::KIND_BOX ? Walk::children($n)[0] : $n;
    }

    private static function asAdd(Node $n): Add { return $n; }
    private static function asSub(Node $n): Sub { return $n; }
    private static function asMul(Node $n): Mul { return $n; }
    private static function asReturn(Node $n): Return_ { return $n; }
    private static function asStoreProperty(Node $n): StoreProperty { return $n; }
    private static function asStoreStaticProp(Node $n): StoreStaticProp_ { return $n; }
    private static function asStoreElement(Node $n): StoreElement { return $n; }
    private static function asArrayLit(Node $n): ArrayLit { return $n; }
    private static function asTernary(Node $n): Ternary { return $n; }
    private static function asMatch(Node $n): Match_ { return $n; }
}
