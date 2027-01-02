<?php declare(strict_types = 1);

namespace Bug15747;

function foo(string $x, string $txt): void {
    if ($x === 'M') {
        $list_txt = explode("\n", $txt);
    }
    if ($x === 'M') {
        foreach ($list_txt as $foo) {
            //..
        }
    }
}