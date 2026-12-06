<?php
// get hooks that build fresh strings and set hooks that replace them: the held results and old values are freed.
class Person
{
    public string $first = "";
    public string $last = "";
    public string $full { get => $this->first . " " . $this->last; }
    private string $tag = "";
    public string $label {
        get => "<" . $this->tag . ">";
        set(string $v) { $this->tag = \strtoupper($v); }
    }
}

function step(Person $p, int $i): int
{
    $p->first = "a" . $i;
    $p->last = "b" . $i;
    $p->label = "x" . $i;
    $n = 0;
    for ($j = 0; $j < 3; $j++) {
        $n += \strlen($p->full) + \strlen($p->label);
    }
    return $n;
}

$p = new Person();
$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += step($p, $i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 300000; $i++) {
    $n += step($p, $i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
