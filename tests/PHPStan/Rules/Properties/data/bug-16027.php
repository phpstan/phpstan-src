<?php declare(strict_types = 1); // lint >= 8.0

namespace Bug16027Properties;

class A
{
	public int $n = 0;
	/** @var list<int> */
	public array $items = [];
}

class B
{
	public string $n = '';
	/** @var list<string> */
	public array $items = [];
}

function copyThroughVariable(A|B $ab): void
{
	$v = $ab->n;
	$ab->n = $v;
}

function fromOwnItems(A|B $ab): void
{
	foreach ($ab->items as $item) {
		$ab->n = $item;
	}
}

function fromOtherItems(A|B $ab, A|B $other): void
{
	foreach ($other->items as $item) {
		$ab->n = $item;
	}
}

function copyThroughReassignedReceiver(A|B $ab, A|B $other): void
{
	$v = $ab->n;
	$ab = $other;
	$ab->n = $v;
}
