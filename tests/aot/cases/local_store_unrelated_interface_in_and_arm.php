<?php
// A local stored an unrelated interface in one arm of `&&` kept the entry interface past the join: Twig Parser::parseExpression dispatched an infix call to a prefix parser.
interface EP { public function getPrecedence(): int; }
interface Pre extends EP { public function parse(string $p, int $t): string; }
interface Inf extends EP { public function parse(string $p, string $l, int $t): string; }
final class Un implements Pre { public function __construct(private string $n) {} public function getPrecedence(): int { return 5; } public function parse(string $p, int $t): string { return "un:" . $this->n . $p . $t; } }
final class Fi implements Inf { public function __construct(private string $n) {} public function getPrecedence(): int { return 7; } public function parse(string $p, string $l, int $t): string { return "fi:" . $this->n . $p . $l . $t; } }
final class Lit implements Pre { public function getPrecedence(): int { return 0; } public function parse(string $p, int $t): string { return "lit"; } }
final class Reg {
    /** @var array<string, array<string, EP>> */
    private array $by = [];
    /** @var array<string, EP> */
    private array $byClass = [];
    public function add(string $i, string $n, EP $e): void { $this->by[$i][$n] = $e; $this->byClass[$e::class] = $e; }
    /**
     * @template T of EP
     * @param class-string<T> $class
     * @return T|null
     */
    public function getByClass(string $class): ?EP { return $this->byClass[$class] ?? null; }
    /**
     * @template T of EP
     * @param class-string<T> $interface
     * @return T|null
     */
    public function getByName(string $interface, string $name): ?EP { return $this->by[$interface][$name] ?? null; }
}
final class P {
    private int $i = 0;
    private array $toks = ['-', '|', '|', 'x'];
    public function __construct(private Reg $r) {}
    private function cur(): string { return $this->toks[$this->i] ?? ''; }
    public function parseExpression(int $precedence = 0): string {
        $t = $this->cur();
        if ($t !== '' && $ep = $this->r->getByName(Pre::class, $t)) {
            $this->i++;
            $expr = $ep->parse('p', 1);
        } else {
            $expr = $this->r->getByClass(Lit::class)->parse('p', 2);
        }
        $t = $this->cur();
        while ($t !== '' && ($ep = $this->r->getByName(Inf::class, $t)) && $ep->getPrecedence() >= $precedence) {
            $this->i++;
            $expr = $ep->parse('p', $expr, 3);
            $t = $this->cur();
        }
        return $expr;
    }
}
$r = new Reg; $r->add(Pre::class, '-', new Un('neg')); $r->add(Inf::class, '|', new Fi('flt')); $r->add(Pre::class, 'lit', new Lit);
echo (new P($r))->parseExpression(), "\n";
