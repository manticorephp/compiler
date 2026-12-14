<?php
// `catch (Error | BadMethodCallException $e)` types $e Throwable, not the Stringable both also are
class Mail {
    public function __toString(): string { return 'mail'; }
    /** @param list<mixed> $parameters */
    public function __call($method, $parameters): static { return $this; }
}
class Fwd {
    /** @param list<mixed> $p */
    public function forward(object $o, string $m, array $p): mixed
    {
        try {
            return $o->{$m}(...$p);
        } catch (\Error|\BadMethodCallException $e) {
            if (!\preg_match('~^Call to undefined method (?P<class>[^:]+)::(?P<method>[^\(]+)\(\)$~', $e->getMessage(), $matches)) {
                throw $e;
            }
            return 'undefined ' . $matches['method'];
        }
    }
}
class T { public function boom(): string { throw new \BadMethodCallException('bad'); } }
$f = new Fwd();
echo $f->forward(new T(), 'nope', []), "\n";
try { $f->forward(new T(), 'boom', []); } catch (\BadMethodCallException $e) { echo 'rethrown ', $e->getMessage(), "\n"; }
echo $f->forward(new Mail(), 'x', []), "\n";
