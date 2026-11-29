<?php declare(strict_types = 1);

namespace Bug3006Types;

use function PHPStan\Testing\assertType;

/** @phpstan-type Selection array<string, true|Selection> */
class ResolveInfo
{

	/**
	 * @return Selection
	 */
	public function getFieldSelection(int $depth = 0): array
	{
		return [];
	}

}

function (ResolveInfo $info): void {
	$selection = $info->getFieldSelection();
	assertType('array<string, Selection|true>', $selection);
	assertType('array<string, Selection|true>|true', $selection['a']);
	if (is_array($selection['a'])) {
		assertType('array<string, Selection|true>|true', $selection['a']['b']);
	}
};
