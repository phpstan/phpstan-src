<?php // lint >= 8.1

namespace EnumInterfaceNarrowing;

use IteratorAggregate;
use Traversable;
use UnitEnum;
use function iterator_to_array;
use function PHPStan\Testing\assertType;

/** @template T */
class Items
{

	/** @return list<T> */
	public function all(): array
	{
		return [];
	}

}

/** @param Items<string>|UnitEnum $selection */
function narrowUnitEnum(Items|UnitEnum $selection): void
{
	if ($selection instanceof Items) {
		assertType('EnumInterfaceNarrowing\Items<string>', $selection);
		assertType('list<string>', $selection->all());
	} else {
		assertType('UnitEnum', $selection);
	}
}

enum Keys implements IteratorAggregate
{

	case A;

	public function getIterator(): Traversable
	{
		yield 1;
	}

}

function values(Traversable&UnitEnum $value): array
{
	assertType('Traversable&UnitEnum', $value);

	return iterator_to_array($value);
}

function checkTraversableAndUnitEnum(Traversable $traversable, UnitEnum $enum): void
{
	assertType('bool', $traversable instanceof UnitEnum);
	assertType('bool', $enum instanceof Traversable);
	values(Keys::A);
}
