<?php
class RefEx extends Exception
{
    public function hint(string $h): void
    {
        $m = &$this->message;
        $m .= ' / ' . $h;
    }
}
$e = new RefEx('base');
$e->hint('one');
echo $e->getMessage(), "\n";
throw $e;
