<?php // lint >= 8.0

namespace ConditionNarrowsOnItsScope;

use function PHPStan\Testing\assertType;

class Node
{

	/** @var list<int> */
	public array $items = [];

	public string $name = '';

	public ?int $position = null;

	public ?Node $next = null;

	/**
	 * @phpstan-pure
	 * @return list<int>
	 */
	public function getItems(): array
	{
		return $this->items;
	}

	/** @phpstan-pure */
	public function getPosition(int $offset): ?int
	{
		return $this->position;
	}

	public function ownProperty(): void
	{
		if (count($this->items) > 0 && count($this->items) <= 12) {
			return;
		}

		assertType('0|int<13, max>', count($this->items));
	}

}

/** @param array<int> $a */
function variable(array $a, string $s): void
{
	if (count($a) === 0 || count($a) === 2) {
		assertType('0|2', count($a));
	} else {
		assertType('1|int<3, max>', count($a));
	}

	if (strlen($s) === 0 || strlen($s) === 3 || strlen($s) > 255) {
		assertType('0|3|int<256, max>', strlen($s));
	}

	assertType('0|\'x\'|int<256, max>', strlen($s) === 0 || strlen($s) > 255 ? strlen($s) : 'x');
}

/** @param array<int> $a */
function loop(array $a): void
{
	while (count($a) !== 0 && count($a) !== 2) {
		array_pop($a);
	}

	assertType('0|2', count($a));
}

/** @param array<int> $a */
function afterUnrelatedCondition(array $a): void
{
	if (count($a) === 0 || count($a) === 2) {
	}

	if (in_array(count($a), [0, 2], true)) {
		assertType('0|2', count($a));
	}
}

function propertyInArgument(Node $node): void
{
	if (strlen($node->name) === 0 || strlen($node->name) > 255) {
		assertType('0|int<256, max>', strlen($node->name));
	}

	if (count($node->items) > 0 && count($node->items) <= 12) {
		return;
	}

	assertType('0|int<13, max>', count($node->items));
}

function callInArgument(Node $node): void
{
	if (count($node->getItems()) === 0 || count($node->getItems()) === 2) {
		assertType('0|2', count($node->getItems()));
	}
}

function nullsafe(?Node $node, int $offset): void
{
	if ($node?->position === null || $node?->position > 2) {
		assertType('int<3, max>|null', $node?->position);
	}

	if ($node?->getPosition($offset) === null || $node?->getPosition($offset) > 2) {
		assertType('int<3, max>|null', $node?->getPosition($offset));
	}

	if ($node?->items !== null && count($node?->items) <= 2) {
		return;
	}

	assertType('(non-empty-list<int>&hasOffsetValue(1, int)&hasOffsetValue(2, int))|null', $node?->items);
}

function nullsafeOnProperty(Node $node): void
{
	if ($node->next?->position === null || $node->next?->position > 2) {
		assertType('int<3, max>|null', $node->next?->position);
	}

	if ($node->next?->items === null || $node->next?->items === [1]) {
		assertType('array{1}|null', $node->next?->items);
	}
}
