<?php
// Final class: typed int/float/string/bool props, constructor, methods reading and writing $this.
final class Account
{
    public int $ops = 0;
    public bool $frozen = false;
    private float $balance;
    private string $owner;

    public function __construct(string $owner, float $start)
    {
        $this->owner = $owner;
        $this->balance = $start;
    }

    public function deposit(float $amt): float
    {
        $this->balance = $this->balance + $amt;
        $this->ops++;
        return $this->balance;
    }

    public function withdraw(int $amt): bool
    {
        if ($this->frozen || $amt > $this->balance) {
            return false;
        }
        $this->balance -= $amt;
        $this->ops += 1;
        return true;
    }

    public function owner(): string { return $this->owner; }
    public function balance(): float { return $this->balance; }
    public function rename(string $s): void { $this->owner = $s . "!"; }
}

$a = new Account("ann", 10.5);
echo $a->owner(), " ", $a->balance(), "\n";
echo $a->deposit(4.25), "\n";
echo $a->withdraw(3) ? "ok" : "no", " ", $a->balance(), "\n";
echo $a->withdraw(100) ? "ok" : "no", "\n";
$a->frozen = true;
echo $a->withdraw(1) ? "ok" : "no", " ops=", $a->ops, "\n";
$a->rename("bob" . $a->ops);
echo $a->owner(), "\n";
$a->ops = $a->ops * 10;
echo $a->ops, " ", $a->frozen ? "frozen" : "open", "\n";
