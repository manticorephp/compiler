<?php
class CellEx extends Exception
{
    public function never(string $h): void
    {
        $m = &$this->message;
        $m .= $h;
    }
}
throw new CellEx('plain message');
