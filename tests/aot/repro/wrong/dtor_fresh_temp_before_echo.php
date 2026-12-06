<?php
// A fresh object used only as a property-read base must be destroyed before echo prints the read value.
// issue: #719
final class T {
    public function __construct(public string $n) {}
    public function __destruct() { echo "close ", $this->n, "\n"; }
}
function make(string $n): T { return new T($n); }
echo make("tmp")->n, "\n";
echo "end\n";
