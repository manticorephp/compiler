<?php
// `new static(int, string, …)` in a base factory whose subclasses take other constructor parameters: the late-static copy
// for such a subclass is php's TypeError when it runs; the match over it still compiles
class HttpEx extends RuntimeException {
    public function __construct(private int $status, string $message = '', ?\Throwable $previous = null, private array $headers = [], int $code = 0)
    { parent::__construct($message, $code, $previous); }
    public function status(): int { return $this->status; }
    public static function fromStatusCode(int $statusCode, string $message = '', ?\Throwable $previous = null, array $headers = [], int $code = 0): self
    {
        return match ($statusCode) {
            400 => new BadReq($message, $previous, $code, $headers),
            default => new static($statusCode, $message, $previous, $headers, $code),
        };
    }
}
class BadReq extends HttpEx {
    public function __construct(string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = [])
    { parent::__construct(400, $message, $previous, $headers, $code); }
}
class NotAllowed extends HttpEx {
    public function __construct(array $allow, string $message = '', ?\Throwable $previous = null, int $code = 0, array $headers = [])
    { parent::__construct(405, $message, $previous, $headers, $code); }
}
$e = HttpEx::fromStatusCode(400, 'bad'); echo get_class($e), ' ', $e->status(), ' ', $e->getMessage(), "\n";
$e = HttpEx::fromStatusCode(418, 'tea'); echo get_class($e), ' ', $e->status(), "\n";
$e = BadReq::fromStatusCode(400, 'b2'); echo get_class($e), "\n";
try { BadReq::fromStatusCode(500, 'x'); } catch (TypeError $t) { echo 'TypeError: ', explode(', called', $t->getMessage())[0], "\n"; }
$n = new NotAllowed(['GET'], 'no'); echo $n->status(), "\n";
