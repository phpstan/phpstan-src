<?php declare(strict_types = 1);

namespace Bug15747;

use PHPStan\TrinaryLogic;
use function PHPStan\Testing\assertVariableCertainty;

function foo(string $x, string $txt): void {
    if ($x === 'M') {
        $list_txt = explode("\n", $txt);
    }
    if ($x === 'M') {
        assertVariableCertainty(TrinaryLogic::createYes(), $list_txt);
        foreach ($list_txt as $foo) {
            //..
        }
    }
}