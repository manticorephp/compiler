<?php

namespace Geo;

interface Drawable
{
    public function draw(Pen $p): string;
}

/** Calls into classes of the program and of another library, none of which it was compiled with. */
class Pen
{
    protected string $ink = 'blue';
    private int $strokes = 0;

    /** @param Drawable[] $all */
    public function drawAll(array $all): string
    {
        $out = [];
        foreach ($all as $d) {
            $out[] = $d->draw($this) . '/' . $this->ink;
        }
        return \implode(' ', $out);
    }

    public function stroke(int $n = 1): static
    {
        $this->strokes += $n;
        return $this;
    }

    public function strokes(): int
    {
        return $this->strokes;
    }
}
