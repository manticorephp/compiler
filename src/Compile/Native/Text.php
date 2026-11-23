<?php

namespace Compile\Native;

/**
 * Every function encoded once, in layout order: the text section's bytes, each function's offset and size,
 * the relocations (offsets from the section start) and the `loc` / `cfi` marks. Both object writers, the
 * DWARF and unwind builders and the crash table read it. {@see Program::link} streams each function in as it is
 * selected ({@see add}), so a program's machine code never sits in memory as `Inst` objects all at once.
 */
final class Text
{
    public string $bytes = '';
    /** @var array<string, int> symbol → offset */
    public array $off = [];
    /** @var array<string, int> symbol → size in bytes */
    public array $size = [];
    /**
     * The relocations, offsets from the start of the section, as three parallel lists (one `Reloc` object each was
     * the self-compile's 10 M relocations at ~70 bytes apiece): offset, target symbol, the encoder's type.
     * @var list<int>
     */
    public array $relocOff = [];
    /** @var list<string> */
    public array $relocSym = [];
    /** @var list<int> */
    public array $relocType = [];
    /**
     * symbol → its `loc` / `cfi` marks: byte offsets from the function start, and the marks, interned (2.3 M marks of
     * the self-compile, each an `[offset, Inst]` pair with its own `Inst`, were half a gigabyte).
     * @var array<string, list<int>>
     */
    public array $markOff = [];
    /** @var array<string, list<Inst>> */
    public array $markIn = [];
    /** @var array<string, Inst> mark key → the shared mark */
    private array $intern = [];
    /** machine instructions added (labels and marks excluded) */
    public int $insts = 0;
    private ?CodeEncoder $enc = null;

    /** @param array<string, Inst[]> $functions */
    public static function encode(array $functions): self
    {
        $t = new self();
        foreach ($functions as $name => $insts) {
            $t->add((string)$name, InstList::of($insts));
        }
        return $t;
    }

    /** Append function `$name`'s machine code. */
    public function add(string $name, InstList $insts): void
    {
        $this->put($name, $this->piece($name, $insts));
    }

    /**
     * Function `$name`'s machine code encoded, for {@see put} to place later: `Program::link` encodes a function as soon
     * as it is selected, so its instructions are garbage at once.
     */
    public function piece(string $name, InstList $insts): CodePiece
    {
        $enc = $this->enc ??= Target::encoder();
        try {
            $code = $enc->encode($insts);
        } catch (\LogicException $e) {
            throw new \LogicException($e->getMessage() . ' (in function `' . $name . '`)');
        }
        $n = 0;
        $c = $insts->count();
        for ($i = 0; $i < $c; $i++) {
            $n += $insts->emitsNothing($i) ? 0 : 1;
        }
        /** @var list<Inst> $mi */
        $mi = [];
        foreach ($enc->markIn() as $in) {
            $k = $in->op . "\x1f" . \implode(',', $in->r) . "\x1f" . (string)$in->imm . "\x1f" . $in->sym;
            if (!isset($this->intern[$k])) {
                $this->intern[$k] = $in;
            }
            $mi[] = $this->intern[$k];
        }
        return new CodePiece($code, $enc->relocOff(), $enc->relocSym(), $enc->relocType(), $enc->markOff(), $mi, $n);
    }
    /** Append function `$name`'s encoded machine code. */
    public function put(string $name, CodePiece $c): void
    {
        $at = \strlen($this->bytes);
        $this->off[$name] = $at;
        $this->size[$name] = \strlen($c->bytes);
        foreach ($c->relocOff as $i => $o) {
            $this->relocOff[] = $at + $o;
            $this->relocSym[] = $c->relocSym[$i];
            $this->relocType[] = $c->relocType[$i];
        }
        if ($c->markOff !== []) {
            $this->markOff[$name] = $c->markOff;
            $this->markIn[$name] = $c->markIn;
        }
        $this->bytes .= $c->bytes;
        $this->insts += $c->insts;
    }
}
