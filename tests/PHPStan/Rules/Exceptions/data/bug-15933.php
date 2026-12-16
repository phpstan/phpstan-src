<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15933;

use Ds\Set;
use UnderflowException;

/**
 * Ds\Set::first() throws UnderflowException on an empty set.
 *
 * @param Set<int> $set
 */
function firstOrNull(Set $set): ?int
{
	try {
		return $set->first();
	} catch (UnderflowException) {
		return null;
	}
}

/**
 * Same for Ds\Set::last().
 *
 * @param Set<int> $set
 */
function lastOrNull(Set $set): ?int
{
	try {
		return $set->last();
	} catch (UnderflowException) {
		return null;
	}
}
