<?php
// @allow-undefined-traps
// `$this->p ??= class_exists(Absent::class) ? new Absent() : throw new LogicException(...)`: the throw arm as a value
final class L {
    private ?\Absent\ExpressionLanguage $expressionLanguage = null;
    public function get(): \Absent\ExpressionLanguage
    {
        return $this->expressionLanguage ??= class_exists(\Absent\ExpressionLanguage::class)
            ? new \Absent\ExpressionLanguage()
            : throw new \LogicException('Unable to use expressions.');
    }
}
try { (new L())->get(); } catch (\LogicException $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
