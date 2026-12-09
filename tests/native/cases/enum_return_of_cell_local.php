<?php
enum TT: int { case T_NONE = 0; case T_SELECT = 105; }
function t(string $n): TT { $type = constant($n); return $type; }
echo t('TT::T_SELECT')->name, "\n";
function v(string $n): TT { $t = TT::T_NONE; $t = constant($n); if ($t->value > 100) { return $t; } return TT::T_NONE; }
echo v('TT::T_SELECT')->name, "\n";
