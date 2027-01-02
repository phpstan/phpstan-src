<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Arg;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;
use PHPStan\Type\TypeUtils;
use function count;

final class HashFunctionArgumentTypeResolver
{

	/**
	 * @param array<int, Arg> $args
	 */
	public static function resolve(array $args, Scope $scope, int $position, ?string $parameterName = null, ?Type $default = null): ?Type
	{
		$index = 0;
		foreach ($args as $arg) {
			$type = $scope->getType($arg->value);
			if (!$arg->unpack) {
				if ($arg->name !== null) {
					if ($parameterName !== null && $arg->name->toString() === $parameterName) {
						return $type;
					}
					continue;
				}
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
			$keyTypes = $array->getKeyTypes();
			$valueTypes = $array->getValueTypes();
			foreach ($valueTypes as $offset => $valueType) {
				$keyType = $keyTypes[$offset] ?? null;
				if ($keyType !== null) {
					$constantStrings = $keyType->getConstantStrings();
					if (count($constantStrings) === 1) {
						if ($parameterName !== null && $constantStrings[0]->getValue() === $parameterName) {
							return $valueType;
						}
						continue;
					}

					$constantIntegers = TypeUtils::getConstantIntegers($keyType);
					if (count($constantIntegers) === 1) {
						if ($constantIntegers[0]->getValue() === $position) {
							return $valueType;
						}
						continue;
					}
				}

				if ($index === $position) {
					return $valueType;
				}
				$index++;
			}
		}

		return $default;
	}

}
