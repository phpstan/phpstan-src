<?php // lint >= 8.0

namespace StoredConditionNarrowsOnItsScope;

use function PHPStan\Testing\assertType;

class Node
{

	/** @var list<int> */
	public array $items = [];

	public ?int $position = null;

}

/** @param array<int> $a */
function condition(array $a, Node $node, ?Node $nullable): void
{
	$zeroOrTwo = count($a) === 0 || count($a) === 2;
	if ($zeroOrTwo) {
		assertType('0|2', count($a));
	} else {
		assertType('1|int<3, max>', count($a));
	}

	$fewItems = count($node->items) > 0 && count($node->items) <= 12;
	if (!$fewItems) {
		assertType('0|int<13, max>', count($node->items));
	}

	$noneOrHigh = $nullable?->position === null || $nullable?->position > 2;
	if ($noneOrHigh) {
		assertType('int<3, max>|null', $nullable?->position);
	} else {
		assertType('int<min, 2>', $nullable?->position);
	}
}

/** @param array<int> $a */
function twoLimits(array $a): void
{
	$zeroOrMany = count($a) === 0 || count($a) > 2;
	if (!$zeroOrMany) {
		assertType('int<1, 2>', count($a));
	}
}
