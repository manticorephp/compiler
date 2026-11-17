<?php
// Destructors: scope exit, reassignment, null, unset, nested members after the owner's destructor,
// resurrection (destructor runs once), objects alive at the end (globals in reverse, then statics).
class Res
{
    public static int $live = 0;
    public function __construct(public string $n, public ?Res $child = null)
    {
        self::$live++;
        echo "open ", $n, "\n";
    }
    public function __destruct()
    {
        self::$live--;
        echo "close ", $this->n, $this->child === null ? "" : " (child " . $this->child->n . ")", "\n";
    }
}

final class Phoenix
{
    public static ?Phoenix $saved = null;
    public int $deaths = 0;
    public function __destruct()
    {
        $this->deaths++;
        echo "phoenix dies ", $this->deaths, "\n";
        if ($this->deaths === 1) {
            self::$saved = $this;
        }
    }
}

class Holder { public static ?Res $keep = null; }

function scope(): void
{
    $r = new Res("scoped");
    echo "in scope\n";
}

function make(string $n): Res { return new Res($n); }

scope();
$a = new Res("a", new Res("a.child"));
$b = new Res("b");
$b = new Res("b2");
$c = new Res("c");
$c = null;
$d = new Res("d");
unset($d);
Holder::$keep = new Res("static");
$t = make("tmp");
echo $t->n, " live=", Res::$live, "\n";
$t = make("tmp2");
$p = new Phoenix();
$p = null;
echo "saved ", Phoenix::$saved === null ? "no" : "yes", "\n";
Phoenix::$saved = null;
echo "end live=", Res::$live, "\n";
