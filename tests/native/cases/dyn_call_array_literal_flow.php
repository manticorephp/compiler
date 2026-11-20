<?php
// Only array-literal strings that flow to a callable position are thunked; the rest stay data
function apply(callable $f, string $v): string { return $f($v); }
function run(array $fs, string $v): void { foreach ($fs as $f) { echo apply($f, $v), "\n"; } }
final class Pipe
{
    /** @var string[] */
    private array $steps = [];
    public function add(string $s): self { $this->steps[] = $s; return $this; }
    public function go(string $v): string { foreach ($this->steps as $s) { $v = $s($v); } return $v; }
}
$words = ['banana', 'date', 'trim'];
echo implode(',', $words), "\n";
run(['strrev', 'ucfirst'], 'abc');
$nested = ['up' => ['strtoupper', 'lcfirst']];
echo $nested['up'][0]('xy'), ' ', $nested['up'][1]('XY'), "\n";
echo (new Pipe())->add('strrev')->add('ucwords')->go('olleh dlrow'), "\n";
$more = array_merge(['str_rot13'], []);
echo $more[0]('uryyb'), "\n";
