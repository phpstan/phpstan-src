<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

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
		foreach ($type->getConstantStrings() as $constantString) {
			if (!$accepts($constantString)) {
				return false;
			}

			$type = TypeCombinator::remove($type, $constantString);
		}

		return $type instanceof NeverType;
	}

	public static function holdsOnlyConstantStrings(Type $type): bool
	{
		return self::acceptsEveryConstantString($type, static fn (): bool => true);
	}

}
