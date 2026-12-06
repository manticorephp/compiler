<?php
// A method some classes of the receiver lack is answered by their __call, the others by the method (symfony-console TraceableCommand).
abstract class Cmd { abstract public function name(): string; }
final class HelpCmd extends Cmd { public ?Cmd $cmd = null; public function name(): string { return 'help'; } public function setCommand(Cmd $c): void { $this->cmd = $c; } }
final class ListCmd extends Cmd { public function name(): string { return 'list'; } }
final class Traced extends Cmd {
    public function __construct(private Cmd $inner) {}
    public function name(): string { return 'traced:' . $this->inner->name(); }
    public function __call(string $m, array $a): mixed { echo "fwd $m\n"; return $this->inner->{$m}(...$a); }
}
function pick(int $i): Cmd { return [new HelpCmd(), new Traced(new HelpCmd()), new ListCmd()][$i]; }
foreach ([0, 1] as $i) { $h = pick($i); $h->setCommand(new ListCmd()); echo $h->name(), "\n"; }
try { pick(2)->setCommand(new ListCmd()); } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
