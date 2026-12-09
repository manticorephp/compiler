<?php
abstract class K {
    public ?array $groups = null;
    public function __construct(?array $groups = null) {
        unset($this->groups);
        if (null !== $groups) { $this->groups = $groups; }
    }
    public function __get(string $option): mixed {
        if ('groups' === $option) { $this->groups = ['Default']; return $this->groups; }
        throw new LogicException("no $option");
    }
    public function add(string $g): void {
        if (null === $this->groups && array_key_exists('groups', (array) $this)) { throw new LogicException('x'); }
        if (in_array('Default', $this->groups) && !in_array($g, $this->groups, true)) { $this->groups[] = $g; }
    }
}
final class Len extends K { public function __construct(public ?int $min = null, ?array $groups = null) { parent::__construct($groups); } }
$l = new Len(3);
$l->add('x');
echo json_encode($l->groups), "\n";
$m = new Len(1, ['a']); $m->add('b'); echo json_encode($m->groups), "\n";
final class Wrapped extends K {
    public function __get(string $option): mixed { return parent::__get($option); }
}
$w = new Wrapped(); $w->add('y'); echo json_encode($w->groups), "\n";
