<?php declare(strict_types = 1);

namespace AssignTargetWalkImpure;

/** @phpstan-impure */
function impureName(): string
{
	echo 'x';

	return 'p';
}

/** @phpstan-pure */
function variableName(): int
{
	${impureName()} .= 'x';

	return 1;
}

/**
 * @phpstan-pure
 * @param array<string, int> $a
 */
function arrayDimension(array $a): int
{
	$a[impureName()] = 1;

	return 1;
}

/**
 * @phpstan-pure
 * @param array<string, int> $a
 */
function arrayDimensionAssignOp(array $a): int
{
	$a[impureName()] += 1;

	return 1;
}

/**
 * @phpstan-pure
 * @param array<string, int> $a
 */
function foreachTarget(array $a): int
{
	foreach ([1, 2] as $a[impureName()]) {
	}

	return 1;
}
