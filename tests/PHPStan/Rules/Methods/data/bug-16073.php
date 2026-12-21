<?php // lint >= 8.0

declare(strict_types = 1);

namespace Bug16073;

/** @template T of object */
interface Collection
{
	/** @param T $element */
	public function removeElement(object $element): bool;

	/** @return list<T> */
	public function toArray(): array;
}

final class Book {}
final class Movie {}

final class Shelf
{
	/**
	 * @param Collection<Book> $books
	 * @param Collection<Movie> $movies
	 */
	public function __construct(private Collection $books, private Collection $movies) {}

	/** @return Collection<Book> */
	public function getBooks(): Collection { return $this->books; }

	/** @return Collection<Movie> */
	public function getMovies(): Collection { return $this->movies; }

	/** @phpstan-impure */
	public function shuffle(): void {}
}

function reported(Shelf $shelf): void
{
	foreach (['Books', 'Movies'] as $kind) {
		foreach ($shelf->{'get' . $kind}()->toArray() as $item) {
			$shelf->{'get' . $kind}()->removeElement($item);
		}
	}
}

function accepted(Shelf $shelf): void
{
	foreach (['Books', 'Movies'] as $kind) {
		$items = $shelf->{'get' . $kind}();
		foreach ($items->toArray() as $item) {
			$items->removeElement($item);
		}
	}
}

function nameReassigned(Shelf $shelf): void
{
	foreach (['Books', 'Movies'] as $kind) {
		foreach ($shelf->{'get' . $kind}()->toArray() as $item) {
			$kind = $kind === 'Books' ? 'Movies' : 'Books';
			$shelf->{'get' . $kind}()->removeElement($item);
		}
	}
}

function receiverShuffled(Shelf $shelf): void
{
	foreach (['Books', 'Movies'] as $kind) {
		foreach ($shelf->{'get' . $kind}()->toArray() as $item) {
			$shelf->shuffle();
			$shelf->{'get' . $kind}()->removeElement($item);
		}
	}
}

final class Library
{
	/**
	 * @param Collection<Book>|Collection<Movie> $collection
	 * @param Collection<Book>|Collection<Movie> $other
	 */
	public function __construct(public Collection $collection, public Collection $other) {}
}

function property(Library $library): void
{
	foreach ($library->collection->toArray() as $item) {
		$library->collection->removeElement($item);
	}
}

function otherProperty(Library $library): void
{
	foreach ($library->collection->toArray() as $item) {
		$library->other->removeElement($item);
	}
}

function propertyReassigned(Library $library, Library $otherLibrary): void
{
	foreach ($library->collection->toArray() as $item) {
		$library->collection = $otherLibrary->collection;
		$library->collection->removeElement($item);
	}
}

final class IntValues
{
	/** @return list<int> */
	public static function values(): array { return [1]; }

	public static function check(int $value): void {}
}

final class StringValues
{
	/** @return list<string> */
	public static function values(): array { return ['a']; }

	public static function check(string $value): void {}
}

final class Registry
{
	/** @param class-string<IntValues>|class-string<StringValues> $className */
	public function __construct(public string $className) {}
}

function staticProperty(Registry $registry): void
{
	foreach ($registry->className::values() as $value) {
		$registry->className::check($value);
	}
}

function staticPropertyReassigned(Registry $registry, Registry $otherRegistry): void
{
	foreach ($registry->className::values() as $value) {
		$registry->className = $otherRegistry->className;
		$registry->className::check($value);
	}
}
