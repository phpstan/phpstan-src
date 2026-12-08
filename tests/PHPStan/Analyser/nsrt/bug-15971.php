<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug15971Nsrt;

// how the templates of the wrappers are inferred in a function body;
// Bug15971Test checks the ancestor without bleeding edge, which hides the bug

use function PHPStan\Testing\assertType;

/** @template T */
interface Box
{
	/** @return T */
	public function get(): mixed;
}

/** @implements Box<int> */
final class IntBox implements Box
{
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

	public function get(): mixed
	{
		return $this->box->get();
	}
}

/**
 * @template TBox of Box
 * @implements Box<template-type<TBox, Box, 'T'>>
 */
final class LazyWrapper implements Box
{
	/** @var TBox|null */
	private ?Box $box = null;

	/** @param TBox $box */
	public function set(Box $box): void
	{
		$this->box = $box;
	}

	public function get(): mixed
	{
		return $this->box?->get();
	}
}

/**
 * @template T
 * @param Box<T> $box
 * @return T
 */
function unbox(Box $box): mixed
{
	return $box->get();
}

/** @param Box<int> $box */
function takeIntBox(Box $box): void {}

/** @param LazyWrapper<IntBox> $lazy */
function fromPhpDoc(LazyWrapper $lazy): void
{
	assertType('int', $lazy->get());
	assertType('int', unbox($lazy));
}

function fromConstructor(): void
{
	$wrapper = new BoxWrapper(new IntBox());
	assertType('Bug15971Nsrt\BoxWrapper<Bug15971Nsrt\IntBox>', $wrapper);
	takeIntBox($wrapper);
	assertType('Bug15971Nsrt\BoxWrapper<Bug15971Nsrt\IntBox>', $wrapper);
	assertType('int', $wrapper->get());
	assertType('int', unbox($wrapper));
}

function fromLaterCall(): void
{
	// TBox is inferred from the call after `new`
	$lazy = new LazyWrapper();
	$lazy->set(new IntBox());
	assertType('Bug15971Nsrt\LazyWrapper<Bug15971Nsrt\IntBox>', $lazy);
	assertType('int', $lazy->get());
	assertType('int', unbox($lazy));
}

function fromAncestorUsageOnly(): void
{
	// Box<int> does not tell which Box TBox is, so it stays its bound
	$lazy = new LazyWrapper();
	takeIntBox($lazy);
	assertType('Bug15971Nsrt\LazyWrapper<Bug15971Nsrt\Box>', $lazy);
	assertType('mixed', $lazy->get());
	assertType('mixed', unbox($lazy));
}
