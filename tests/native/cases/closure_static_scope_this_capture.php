<?php
// A closure a static method makes captures no object: its $this word is a cell the body reads only once bound (symfony Ask::tryFrom compiles).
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
