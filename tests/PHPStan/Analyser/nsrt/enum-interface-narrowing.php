<?php // lint >= 8.1

namespace EnumInterfaceNarrowing;

use UnitEnum;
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
