<?php

namespace Compile\Native;

use Compile\Mir\Call;
use Compile\Mir\Node;

/**
 * Fibers (docs/design/native/fibers.md): the {@see FIB_NAT} builtins prelude/native/fiber.php is written over. The
 * switch and the fiber stack's base frame are machine code ({@see FiberRuntime::code}); a fiber destroyed while
 * suspended is resumed with the generators' destroy marker raised at its suspension point, which every catch of a
 * fiber program lets pass ({@see genPass}) while finally bodies run.
 */
trait LowerFibers
{
    /** @var array<string, bool> native builtins of prelude/native/fiber.php */
    public const FIB_NAT = ['__nat_fib_stack' => true, '__nat_fib_unstack' => true, '__nat_fib_make' => true,
        '__nat_fib_jump' => true, '__nat_fib_ctx' => true, '__nat_fib_unctx' => true, '__nat_fib_main' => true,
        '__nat_fib_save' => true, '__nat_fib_load' => true, '__nat_fib_cur' => true, '__nat_fib_set' => true,
        '__nat_fib_kill' => true, '__nat_fib_env' => true, '__nat_fib_in' => true, '__nat_fib_suspend' => true];
    /** The method {@see fibBuiltin} calls for `__nat_fib_suspend` on the running fiber. */
    private const FIB_SUSPEND = 'Fiber__natSuspend';

    /** The program has fibers: its catches let the destroy marker pass. */
    private function fiberProgram(): bool
    {
        return isset($this->callees[FiberRuntime::ENTRY]);
    }

    /**
     * Functions the reachable walk adds for `$n`: the PHP entry a fiber stack's base frame calls.
     * @return string[]
     */
    private static function fiberCallees(Node $n): array
    {
        if (!($n instanceof Call)) {
            return [];
        }
        return $n->function === '__nat_fib_make' ? [FiberRuntime::ENTRY] : ($n->function === '__nat_fib_suspend' ? [self::FIB_SUSPEND] : []);
    }

    /** The {@see FIB_NAT} builtins; -1 when `$n` is none. */
    private function fibBuiltin(Call $n): int
    {
        $fn = $n->function;
        if (!isset(self::FIB_NAT[$fn])) {
            return -1;
        }
        $this->rt->fibers = true;
        /** @var int[] $a */
        $a = [];
        foreach ($n->args as $arg) {
            $a[] = $this->expr($arg);
        }
        switch ($fn) {
            case '__nat_fib_env':
                return $this->call(FiberRuntime::ENV, [], 'i');
            case '__nat_fib_stack':
                return $this->call(FiberRuntime::STACK, $a, 'i');
            case '__nat_fib_unstack':
                $this->call(FiberRuntime::UNSTACK, $a, '');
                return $this->kInt(0);
            case '__nat_fib_make':
                return $this->call(FiberRuntime::MAKE, $a, 'i');
            case '__nat_fib_jump':
                return $this->call(FiberRuntime::JUMP, $a, 'i');
            case '__nat_fib_ctx':
                return $this->call('calloc', [$this->kInt(1), $this->kInt(FiberRuntime::CTX)], 'i');
            case '__nat_fib_unctx':
                $this->call(FiberRuntime::UNCTX, $a, '');
                return $this->kInt(0);
            case '__nat_fib_main':
                $this->rt->bss[FiberRuntime::MAIN] = FiberRuntime::CTX;
                return $this->adrSym(FiberRuntime::MAIN);
            case '__nat_fib_save':
            case '__nat_fib_load':
                $save = $fn === '__nat_fib_save';
                $this->call($save ? FiberRuntime::SAVE : FiberRuntime::LOAD, $a, '');
                if ($this->bt) {
                    $this->call($save ? FiberRuntime::BT_SAVE : FiberRuntime::BT_LOAD, $a, '');
                }
                return $this->kInt(0);
            case '__nat_fib_cur':
                return $this->call(FiberRuntime::CUR, [], 'o');
            case '__nat_fib_in':
                $this->rt->bss[FiberRuntime::CUR_W] = 8;
                $in = $this->f->newVreg();
                $this->emit(new LirOp('cset', $in, [$this->ldw($this->adrSym(FiberRuntime::CUR_W), 0)], 0, true, '', 'ne'));
                return $in;
            case '__nat_fib_suspend':
                // the running fiber as a borrowed receiver: a suspended stack holds no count of its own fiber, so
                // dropping the last reference to a suspended fiber destroys it (php)
                $this->rt->bss[FiberRuntime::CUR_W] = 8;
                $d = $this->f->newVreg();
                $this->f->cellVregs[$d] = true;
                $this->emit(new LirOp('call', $d, [$this->ldw($this->adrSym(FiberRuntime::CUR_W), 0), $a[0]], 0, false, self::symbol(self::FIB_SUSPEND)));
                $this->checkExc($n->ownLive !== [] ? $n->ownLive : $this->stmtLive);
                return $d;
            case '__nat_fib_set':
                $this->rt->bss[FiberRuntime::CUR_W] = 8;
                $this->emit(new LirOp('st', -1, [$a[0], $this->adrSym(FiberRuntime::CUR_W)], 0));
                return $this->kInt(0);
        }
        // __nat_fib_kill
        return $this->genKillAdr();
    }
}
