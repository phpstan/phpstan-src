<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Type;

final class ConstantStringArgumentHelper
{

	/**
	 * Whether the type holds only constant strings and the callback accepts each
	 * of them.
	 *
	 * @param callable(ConstantStringType): bool $accepts
	 */
	public static function acceptsEveryConstantString(Type $type, callable $accepts): bool
	{
		$constantStrings = $type->getConstantStrings();
		if ($constantStrings === []) {
			return false;
		}

		foreach ($constantStrings as $constantString) {
			if (!$accepts($constantString)) {
				return false;
			}
		}

		return true;
	}

}
