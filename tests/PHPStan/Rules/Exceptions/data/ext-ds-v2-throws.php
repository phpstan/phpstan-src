<?php // lint >= 8.0

declare(strict_types = 1);

namespace ExtDsV2Throws;

use Ds\Heap;
use Ds\Map;
use Ds\Seq;
use Ds\Set;
use OutOfBoundsException;
use OutOfRangeException;
use UnderflowException;

/**
 * @param Seq<int> $seq
 */
function seq(Seq $seq): void
{
	try {
		$seq->first();
	} catch (UnderflowException) {
	}

	try {
		$seq->last();
	} catch (UnderflowException) {
	}

	try {
		$seq->pop();
	} catch (UnderflowException) {
	}

	try {
		$seq->shift();
	} catch (UnderflowException) {
	}

	try {
		$seq->get(5);
	} catch (OutOfRangeException) {
	}

	try {
		$seq->set(5, 1);
	} catch (OutOfRangeException) {
	}

	try {
		$seq->remove(5);
	} catch (OutOfRangeException) {
	}

	try {
		$seq->insert(5, 1);
	} catch (OutOfRangeException) {
	}
}

/**
 * @param Map<string, int> $map
 */
function map(Map $map): void
{
	try {
		$map->first();
	} catch (UnderflowException) {
	}

	try {
		$map->last();
	} catch (UnderflowException) {
	}

	try {
		$map->skip(5);
	} catch (OutOfRangeException) {
	}

	try {
		$map->get('foo');
	} catch (OutOfBoundsException) {
	}

	try {
		$map->remove('foo');
	} catch (OutOfBoundsException) {
	}

	try {
		$map->get('foo', 0);
	} catch (OutOfBoundsException) {
	}

	try {
		$map->remove('foo', 0);
	} catch (OutOfBoundsException) {
	}
}

/**
 * @param Set<int> $set
 */
function set(Set $set): void
{
	try {
		$set->get(5);
	} catch (OutOfRangeException) {
	}
}

/**
 * @param Heap<int> $heap
 */
function heap(Heap $heap): void
{
	try {
		$heap->peek();
	} catch (UnderflowException) {
	}

	try {
		$heap->pop();
	} catch (UnderflowException) {
	}
}
