<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\Box_;
use Compile\Mir\Module;
use Compile\Mir\Mul;
use Compile\Mir\Node;
use Compile\Mir\Sub;
use Compile\Mir\Type;
use Compile\Mir\Walk;

/**
 * Turn implicit boxing into explicit {@see Box_} nodes before the ownership
 * plan, so {@see OwnershipFlow} plans the box like any other producer
 * (docs/design/native/cells.md, "Implicit boxing inventory"). Materialized
 * sites: a typed int / float operand of a numeric-cell `+ - *` (the runtime
 * helper reads a cell; an int past 48 bits boxes into a counted BIGINT).
 * Every other inventory site still boxes in the emitter.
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

    private static function asAdd(Node $n): Add { return $n; }
    private static function asSub(Node $n): Sub { return $n; }
    private static function asMul(Node $n): Mul { return $n; }
}
