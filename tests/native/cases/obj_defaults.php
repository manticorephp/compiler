<?php
// Property defaults and promoted constructor parameters (with defaults), float slot edge values.
final class Opts
{
    public int $retries = 3;
    public string $mode = "fast";
    public float $ratio = 0.5;
    public bool $verbose = true;

    public function __construct(public string $name, public int $level = 7, public float $scale = -0.0) {}

    public function describe(): string
    {
        return $this->name . ":" . $this->level . ":" . $this->scale . ":" . $this->retries . ":" . $this->mode . ":" . $this->ratio . ":" . ($this->verbose ? "v" : "q");
    }
}

$o = new Opts("a");
echo $o->describe(), "\n";
$p = new Opts("b", 2, 1.0e20);
echo $p->describe(), "\n";
$p->ratio = 1 / 3;
$p->scale = -2.5e-7;
$p->mode = "slow";
echo $p->describe(), "\n";
$q = new Opts(name: "c", scale: 3.75);
echo $q->describe(), "\n";
