<?php
final class H
{
    public function __construct(private string $p) {}
    public function on(Throwable $e): void { echo $this->p, " ", get_class($e), ": ", $e->getMessage(), "\n"; }
}
$tag = "closure";
set_exception_handler(function (Throwable $e) use ($tag): void { echo $tag, " ", $e->getMessage(), "\n"; });
set_exception_handler([new H("method"), 'on']);
set_exception_handler(function (Throwable $e): void { echo "arrow ", $e->getMessage(), "\n"; });
restore_exception_handler();
echo "start\n";
throw new RuntimeException("boom");
