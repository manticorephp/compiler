<?php

namespace Compile\Mir;

/**
 * The locals of a function both backends keep as an unboxed `int|float` pair (payload + subtype bit) instead of a
 * cell (docs/design/numeric-union.md): every read is typed exactly `int|float` and consumed by a numeric operator
 * (`+ - * /`, unary `-`, `abs`, a compare) over int / float / int|float operands; every store is a statement whose value is
 * int, float or int|float; nothing else names the local (a by-ref, a capture, `static`, `global`, `foreach`, `catch`,
 * `++`, `unset`, `compact` / `extract` reads and writes, an argument all read it as a cell; a by-value return from a
 * cell-typed function boxes the pair there, a fresh value the return hands over with no retain). Parameters
 * and generator bodies are left as they are.
 */
final class NumLocals
{
    /** @var array<string, bool> name → still eligible */
    private array $ok = [];
    /** a `return $x` may box the pair: a by-value cell return (the backends box it fresh, no retain) */
    private bool $retBox = false;

    /** @return array<string, true> */
    public static function of(FunctionDef $fd): array
    {
        if ($fd->isGenerator) {
            return [];
        }
        $s = new self();
        $s->retBox = !$fd->returnsByRef && $fd->returnType->kind === Type::KIND_CELL;
        foreach ($fd->params as $p) {
            $s->ok[$p->name] = false;
        }
        $s->visit($fd->body, null);
        $out = [];
        foreach ($s->ok as $name => $yes) {
            if ($yes) {
                $out[$name] = true;
            }
        }
        return $out;
    }

    private function deny(string $name): void
    {
        $this->ok[$name] = false;
    }

    private function allow(string $name): void
    {
        if (!isset($this->ok[$name])) {
            $this->ok[$name] = true;
        }
    }

    private function visit(Node $n, ?Node $parent): void
    {
        if ($n instanceof MemoryOp_) {
            // the ownership plan's registration / drop / retain of a local: a pair owns nothing, the backends skip it
            return;
        }
        if ($n instanceof LoadLocal) {
            if ($n->type->isNumUnion() && $parent !== null && (self::consumes($parent) || $this->retBox && $parent instanceof Return_)) {
                $this->allow($n->name);
            } else {
                $this->deny($n->name);
            }
        } elseif ($n instanceof StoreLocal) {
            if ($n->value->type->isNumPure() && ($parent instanceof Block || $parent instanceof For_)) {
                $this->allow($n->name);
            } else {
                $this->deny($n->name);
            }
        } elseif ($n instanceof IncDec || $n instanceof StaticLocalDecl_) {
            $this->deny($n->name);
        } elseif ($n instanceof Foreach_) {
            $this->deny($n->valueVar);
            if ($n->keyVar !== null) {
                $this->deny($n->keyVar);
            }
        } elseif ($n instanceof RefBind_ || $n instanceof RefAddr_) {
            $this->deny($n->target);
        } elseif ($n instanceof TryCatch_) {
            foreach ($n->catches as $c) {
                if ($c->var !== null) {
                    $this->deny($c->var);
                }
            }
        }
        foreach (Walk::children($n) as $c) {
            $this->visit($c, $n);
        }
    }

    /** `$p` reads its `int|float` operand as a number, never as a cell. */
    private static function consumes(Node $p): bool
    {
        if ($p instanceof Add || $p instanceof Sub || $p instanceof Mul || $p instanceof Div) {
            $t = $p->type;
            return ($t->isNumUnion() || $t->kind === Type::KIND_FLOAT) && $p->left->type->isNumPure() && $p->right->type->isNumPure();
        }
        if ($p instanceof Call) {
            return $p->function === 'abs' && \count($p->args) === 1;
        }
        if ($p instanceof Neg) {
            return $p->type->isNumUnion() && $p->operand->type->isNumPure();
        }
        if ($p instanceof Cmp) {
            return \in_array($p->op, ['<', '<=', '>', '>=', '==', '!=', '<>', '===', '!=='], true)
                && $p->left->type->isNumPure() && $p->right->type->isNumPure();
        }
        return false;
    }
}
