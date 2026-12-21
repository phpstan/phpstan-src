<?php declare(strict_types = 1);

namespace Bug16073Types;

use function PHPStan\Testing\assertType;

final class Book {}
final class Movie {}

final class Shelf
{
	public function getBooks(): ?Book { return null; }

	public function getMovies(): ?Movie { return null; }
}

/** @param 'Books'|'Movies' $kind */
function narrowed(Shelf $shelf, string $kind, string $name): void
{
	if ($shelf->{'get' . $kind}() === null) {
		return;
	}
	assertType('Bug16073Types\Book|Bug16073Types\Movie', $shelf->{'get' . $kind}());

	$shelf->{'get' . $kind}();
	assertType('Bug16073Types\Book|Bug16073Types\Movie', $shelf->{'get' . $kind}());

	$shelf->{$name}();
	assertType('Bug16073Types\Book|Bug16073Types\Movie|null', $shelf->{'get' . $kind}());
}

/** @param 'Books'|'Movies' $kind */
function nameReassigned(Shelf $shelf, string $kind): void
{
	if ($shelf->{'get' . $kind}() === null) {
		return;
	}
	$kind = 'Movies';
	assertType('Bug16073Types\Movie|null', $shelf->{'get' . $kind}());
}

