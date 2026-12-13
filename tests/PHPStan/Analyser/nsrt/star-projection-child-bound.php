<?php
namespace CoverageGapStarProjectionChildBound;

use function PHPStan\Testing\assertType;

/** @template T of object */
class Box
{
	/** @return T */
	public function get(): object
	{
		throw new \Exception();
	}
}

/**
 * @template T of \DateTime
 * @extends Box<T>
 */
final class DateBox extends Box
{
}

/** @param Box<*> $box */
function f(Box $box): void
{
	$value = $box instanceof DateBox ? $box->get() : null;
	assertType('DateTime|null', $value);
}
