<?php
// Exception::$message turned into a cell slot by a typed reference; Error's slot stays a raw string: the uncaught line must still carry an Error's message.
class CellEx extends Exception
{
    public static function touch(Exception $e, string $h): void
    {
        $m = &$e->message;
        $m .= $h;
    }
}
$e = new Exception('plain');
CellEx::touch($e, '!');
echo $e->getMessage(), "\n";
throw new TypeError('boom');
