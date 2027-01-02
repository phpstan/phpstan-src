<?php // lint >= 8.1

namespace FixFunctionCallableNameCase;

$a = StrLen(...);
$b = \StrLen(...);
$c = strlen(...);
