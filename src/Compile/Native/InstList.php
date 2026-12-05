<?php

namespace Compile\Native;

/**
 * One function's machine instructions as parallel lists, one slot per {@see Inst} field (docs/design/native/compact-ir.md):
 * ~32 bytes an instruction where an `Inst` object with its register array was ~186. The selectors append, the
 * encoders read; {@see at} builds an `Inst` for the one instruction being encoded.
 * Registers pack into one int (count in bits 0..3, register k in bits 4 + 8k), up to {@see PACKED} of them, each
 * 0..255; a longer or wider list (a `cfi same` of every callee-saved register) is kept whole in {@see $wide}, its
 * slot `-1 - index`.
 */
final class InstList
{
    private const PACKED = 7;
    /** @var list<string> */
    public array $op = [];
    /** @var list<int> */
    public array $r = [];
    /** @var list<int> */
    public array $imm = [];
    /** @var list<string> */
    public array $sym = [];
    /** @var list<list<int>> */
    private array $wide = [];

    /** @param list<int> $r */
    public function add(string $op, array $r, int $imm = 0, string $sym = ''): void
    {
        $n = \count($r);
        $w = $n;
        $ok = $n <= self::PACKED;
        for ($k = 0; $ok && $k < $n; $k++) {
            $x = $r[$k];
            if ($x < 0 || $x > 255) {
                $ok = false;
            } else {
                $w |= $x << (4 + 8 * $k);
            }
        }
        if (!$ok) {
            $w = -1 - \count($this->wide);
            $this->wide[] = $r;
        }
        $this->op[] = $op;
        $this->r[] = $w;
        $this->imm[] = $imm;
        $this->sym[] = $sym;
    }

    public function push(Inst $in): void
    {
        $this->add($in->op, $in->r, $in->imm, $in->sym);
    }

    public function count(): int
    {
        return \count($this->op);
    }

    /** @return list<int> instruction `$i`'s registers */
    public function regs(int $i): array
    {
        $w = $this->r[$i];
        if ($w < 0) {
            return $this->wide[-1 - $w];
        }
        /** @var list<int> $out */
        $out = [];
        $n = $w & 15;
        for ($k = 0; $k < $n; $k++) {
            $out[] = ($w >> (4 + 8 * $k)) & 255;
        }
        return $out;
    }

    public function at(int $i): Inst
    {
        return new Inst($this->op[$i], $this->regs($i), $this->imm[$i], $this->sym[$i]);
    }

    /** A label, a note or a mark: no machine instruction. */
    public function emitsNothing(int $i): bool
    {
        $op = $this->op[$i];
        return $op === 'label' || $op === 'note' || $op === 'loc' || $op === 'cfi';
    }

    /** @param Inst[] $insts */
    public static function of(array $insts): self
    {
        $l = new self();
        foreach ($insts as $in) {
            $l->push($in);
        }
        return $l;
    }

    /** @return list<Inst> */
    public function toArray(): array
    {
        /** @var list<Inst> $out */
        $out = [];
        $n = \count($this->op);
        for ($i = 0; $i < $n; $i++) {
            $out[] = $this->at($i);
        }
        return $out;
    }
}
