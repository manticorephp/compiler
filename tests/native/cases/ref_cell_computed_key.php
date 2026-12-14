<?php
class H {
    /** @var array<int, array<int, int>> */
    public array $rp = [];
    /** @param array<int, array<int, int>> $c */
    public function run(array &$c, int $d): void
    {
        $c[] = [1];
        $this->rp[$d] =& $c[array_key_last($c)];
        $this->rp[$d] = [99];
        echo json_encode($c), "\n";
    }
}
$c = [[0]];
(new H)->run($c, 0);
$c2 = [[0]];
$rp = [];
$rp[3] =& $c2[array_key_last($c2)];
$rp[3] = 7;
echo json_encode($c2), "\n";
