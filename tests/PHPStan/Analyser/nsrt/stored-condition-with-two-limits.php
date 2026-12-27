<?php

namespace StoredConditionWithTwoLimits;

use function PHPStan\Testing\assertType;

class Node
{

	/** @var int|null */
	public $position;

}

function property(Node $node): void
{
	$noneOrHigh = $node->position === null || $node->position > 2;
	if (!$noneOrHigh) {
		assertType('int<min, 2>', $node->position);
	}
}
