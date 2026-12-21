<?php declare(strict_types = 1);

namespace DynamicNameCallNarrowing;

use function PHPStan\Testing\assertType;

final class Shelf
{
	public function getBook(): ?string { return null; }

	public function getMovie(): ?string { return null; }

	/** @phpstan-impure */
	public function draw(): ?string { return null; }

	public static function findBook(): ?string { return null; }

	public static function findMovie(): ?string { return null; }

	/** @phpstan-impure */
	public static function drawStatic(): ?string { return null; }
}

/**
 * @param 'getBook'|'getMovie' $pure
 * @param 'getBook'|'draw' $impure
 */
function methodCall(Shelf $shelf, string $pure, string $impure, string $any): void
{
	if ($shelf->{$pure}() !== null) {
		assertType('string', $shelf->{$pure}());
	}

	if ($shelf->{$impure}() !== null) {
		assertType('string|null', $shelf->{$impure}());
	}

	if ($shelf->{$any}() !== null) {
		assertType('mixed', $shelf->{$any}());
	}
}

/**
 * @param 'findBook'|'findMovie' $pure
 * @param 'findBook'|'drawStatic' $impure
 */
function staticCall(string $pure, string $impure): void
{
	if (Shelf::{$pure}() !== null) {
		assertType('string', Shelf::{$pure}());
	}

	if (Shelf::{$impure}() !== null) {
		assertType('string|null', Shelf::{$impure}());
	}
}
