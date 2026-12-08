<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15971Extends;

/** @template T */
abstract class Box
{
	/** @return T */
	abstract public function get(): mixed;
}

/** @extends Box<int> */
final class IntBox extends Box
{
	public function get(): int
	{
		return 1;
	}
}

/**
 * @template TBox of Box
 * @extends Box<template-type<TBox, Box, 'T'>>
 */
final class BoxWrapper extends Box
{
	/** @param TBox $box */
	public function __construct(private Box $box) {}

	public function get(): mixed
	{
		return $this->box->get();
	}
}

/** @param Box<int> $box */
function takeIntBox(Box $box): void {}

/** @param Box<string> $box */
function takeStringBox(Box $box): void {}

$wrapper = new BoxWrapper(new IntBox());
takeIntBox($wrapper);
takeStringBox($wrapper);
