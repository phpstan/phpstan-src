<?php declare(strict_types = 1);

namespace Bug11281;

/** @param mixed[] $values */
function hello(array $values): void
{
    world(array_key_exists('world', $values) ? $values['world'] : 'a string');
}
function world(int $value): void
{
    echo $value;
}
