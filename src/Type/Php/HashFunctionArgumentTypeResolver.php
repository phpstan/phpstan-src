<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Arg;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;
use function count;

final class HashFunctionArgumentTypeResolver
{

	/**
	 * @param array<int, Arg> $args
	 */
	public static function resolve(array $args, Scope $scope, int $position, ?Type $default = null): ?Type
	{
		$index = 0;
		foreach ($args as $arg) {
			$type = $scope->getType($arg->value);
			if (!$arg->unpack) {
				if ($index === $position) {
					return $type;
				}
				$index++;
				continue;
			}

			$constantArrays = $type->getConstantArrays();
			if (!$type->isConstantArray()->yes() || count($constantArrays) !== 1) {
				return null;
			}
			$array = $constantArrays[0];
			if (
				!$array->isUnsealed()->no()
				|| $array->getOptionalKeys() !== []
				|| (count($array->getKeyTypes()) > 1 && !$array->isKeyOrderKnown())
			) {
				return null;
			}
			foreach ($array->getKeyTypes() as $keyType) {
				if (!$keyType->isInteger()->yes()) {
					return null;
				}
			}
			foreach ($array->getValueTypes() as $valueType) {
				if ($index === $position) {
					return $valueType;
				}
				$index++;
			}
		}

		return $default;
	}

}
