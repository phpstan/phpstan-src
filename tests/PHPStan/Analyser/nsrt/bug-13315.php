<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug13315;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type PassThroughArray array<string, string|array<array-key, mixed>>
 */
final class View
{
    /** @param PassThroughArray $passThrough  */
    public function __construct(
        public array $passThrough = [],
    ) {}
}


// functions.php

/**
 * @phpstan-import-type PassThroughArray from View
 * @param PassThroughArray $data
 */
function view(array $data): View
{
    assertType('array<string, array<mixed>|string>', $data);
    return new View($data);
}
