<?php
// isset() of an array property still holding null is false (Laravel Query\Builder::$groupLimit)
class Builder {
    /** @var array|null */ public $groupLimit;
    public array $typed = [];
    public function limit($value, $column) { $this->groupLimit = ['value' => $value, 'column' => $column]; return $this; }
}
function compile(Builder $q) {
    return isset($q->groupLimit) ? 'group ' . $q->groupLimit['value'] : 'plain';
}
$b = new Builder;
var_dump(isset($b->groupLimit), isset($b->typed), count($b->groupLimit ?? [1, 2, 3]));
echo compile($b), "\n";
echo compile($b->limit(2, 'x')), "\n";
$b->groupLimit = null;
echo compile($b), "\n";
