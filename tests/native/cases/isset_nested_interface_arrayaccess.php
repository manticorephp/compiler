<?php
interface OptsI extends ArrayAccess, Countable {}
class Opts implements OptsI {
  public function count(): int { return 4; }
  private array $d = ['multiple' => false, 'required' => true, 'expanded' => false, 'attr' => ['size' => 3]];
  public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
  public function offsetGet(mixed $o): mixed { return $this->d[$o]; }
  public function offsetSet(mixed $o, mixed $v): void { $this->d[$o] = $v; }
  public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
}
$n = static function (OptsI $options, $placeholder) {
    if ($options['multiple']) { return 'multi'; }
    elseif ($options['required'] && ($options['expanded'] || isset($options['attr']['size']) && $options['attr']['size'] > 1)) { return 'big'; }
    return $placeholder;
};
echo $n(new Opts, 'p'), "\n";
