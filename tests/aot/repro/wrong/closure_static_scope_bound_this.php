<?php
// A closure made in a static method and later bound with Closure::bind reads $this as "not in object context" in a nested arrow fn.
// issue: #854
final class Ask {
    public ?\Closure $closure = null;
    public ?\Closure $validator = null;
    public string $q = 'q';
    public static function make(string $name): self
    {
        $self = new self();
        $self->closure = function (string $in) use ($self, $name) {
            if (!$self->validator) {
                $self->validator = fn (mixed $v): mixed => $this->{$name} = $v;
            }
            return $name . '=' . $in . ' ' . $self->q;
        };
        return $self;
    }
}
class Cmd { public string $who = ''; }
$a = Ask::make('who');
$cmd = new Cmd();
$bound = \Closure::bind($a->closure, $cmd, Cmd::class);
echo $bound('x'), "\n";
($a->validator)('Ada');
echo $cmd->who, "\n";
