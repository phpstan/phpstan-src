<?php
namespace CoverageGapB2NewGenericTemplateArg;
use function PHPStan\Testing\assertType;

/** @template T */
class Box {
}

/**
 * @template T
 * @param T $x
 * @return list<T>
 */
function wrap($x): array { return [$x]; }

function f(): void {
	assertType('list<CoverageGapB2NewGenericTemplateArg\Box<mixed>>', wrap(new Box()));
}
