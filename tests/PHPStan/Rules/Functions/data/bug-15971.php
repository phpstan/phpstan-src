<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15971;

/** @template T */
interface Box
{
	/** @return T */
	public function get(): mixed;
}

/** @implements Box<int> */
final class IntBox implements Box
{
	#[Override]
	public function get(): int
	{
		return 1;
	}
}

/**
 * @template TBox of Box
 * @implements Box<template-type<TBox, Box, 'T'>>
 */
final class BoxWrapper implements Box
{
	/** @param TBox $box */
	public function __construct(private Box $box) {}

	#[Override]
	public function get(): mixed
	{
		return $this->box->get();
	}
}

/** @param Box<int> $box */
function takeIntBox(Box $box): void {}

$wrapper = new BoxWrapper(new IntBox());

\PHPStan\dumpType($wrapper);       // BoxWrapper<IntBox>
\PHPStan\dumpType($wrapper->get()); // int: template-type is resolved here

takeIntBox($wrapper);              // ERROR: but expected not to be

