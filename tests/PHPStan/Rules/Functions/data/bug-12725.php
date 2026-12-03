<?php

namespace Bug12725;

/**
 * @param array{bool, string} $a
 * @return array{string, bool} $b
 */
function f($a): array
{
    $a = array_values($a);
    [$x, $y] = $a;
    return [$y, $x];
}

var_dump(f([true, 'xxx']));
var_dump(f([1 => 'yyy', 0 => false]));

