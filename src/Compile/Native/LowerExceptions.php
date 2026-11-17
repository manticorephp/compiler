<?php

namespace Compile\Native;

use Compile\Mir\Node;
use Compile\Mir\NothrowSummary;

/**
 * Error-return exceptions in {@see Lower} (docs/design/native/exceptions.md): a call judged may-throw
 * is followed by `chkexc landing, continue`. Steps 1–2: the only landing is the frame's propagate
 * pad (leave the arena, `ret`) — nothing raises yet, and the drops, pending temps and loop restores
 * a pad owes come with the raise sites (step 4).
 */
trait LowerExceptions
{
    private ?NothrowSummary $nothrow = null;
    private ?Runtime $rt = null;
    private ?LirBlock $propPad = null;

    public function useExceptions(NothrowSummary $nothrow, Runtime $rt): void
    {
        $this->nothrow = $nothrow;
        $this->rt = $rt;
    }

    /** May the user call `$n` leave an exception pending? Without a summary: never checked. */
    private function userCallMayThrow(Node $n): bool
    {
        return $this->nothrow !== null && $this->nothrow->callMayThrow($n);
    }

    /** Is a call to runtime helper `$sym` followed by a check? Read off the helper's own LIR. */
    private function helperMayThrow(string $sym): bool
    {
        return $this->rt !== null && $this->rt->mayThrow($sym);
    }

    private function checkExc(): void
    {
        $cont = $this->f->newBlock();
        $pad = $this->propPad ??= $this->f->newBlock();
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $pad->id, $cont->id));
        $this->start($cont);
    }

    /** The propagate pad goes after the body (cold); main's own `ret` is where `mainStub` tests x28. */
    private function emitPads(): void
    {
        if ($this->propPad === null) {
            return;
        }
        $this->f->blocks[] = $this->propPad;
        $this->cur = $this->propPad;
        if ($this->fn !== '__main') {
            $this->leaveArena();
        }
        $this->emit(new LirOp('ret'));
        $this->propPad = null;
    }
}
