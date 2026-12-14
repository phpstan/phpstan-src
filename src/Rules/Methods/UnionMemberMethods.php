<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ParametersAcceptor;
use function count;

/**
 * A call on a union receiver is checked once per member, with the scope narrowed to it.
 * When every member resolves to the same method with the same signature, like the cases
 * of an enum, the parameter types do not depend on the member, so a single check with
 * the scope of the whole union finds the same errors: an argument each member accepts
 * on its own is accepted as the union of what it is for each of them.
 */
final class UnionMemberMethods
{

	/**
	 * @param non-empty-list<ExtendedMethodReflection> $methods
	 */
	public static function haveSameSignature(array $methods): bool
	{
		$first = $methods[0];
		$firstDeclaringClass = $first->getDeclaringClass()->getDisplayName();
		$firstVariants = $first->getVariants();
		for ($i = 1, $count = count($methods); $i < $count; $i++) {
			$method = $methods[$i];
			if ($method->getDeclaringClass()->getDisplayName() !== $firstDeclaringClass) {
				return false;
			}

			$variants = $method->getVariants();
			if (count($variants) !== count($firstVariants)) {
				return false;
			}

			foreach ($variants as $j => $variant) {
				if (!self::areSameVariants($firstVariants[$j], $variant)) {
					return false;
				}
			}
		}

		return true;
	}

	private static function areSameVariants(ParametersAcceptor $a, ParametersAcceptor $b): bool
	{
		$aParameters = $a->getParameters();
		$bParameters = $b->getParameters();
		if (
			$a->isVariadic() !== $b->isVariadic()
			|| count($aParameters) !== count($bParameters)
			|| !$a->getReturnType()->equals($b->getReturnType())
		) {
			return false;
		}

		foreach ($aParameters as $i => $aParameter) {
			$bParameter = $bParameters[$i];
			if (
				$aParameter->getName() !== $bParameter->getName()
				|| $aParameter->isOptional() !== $bParameter->isOptional()
				|| $aParameter->isVariadic() !== $bParameter->isVariadic()
				|| !$aParameter->passedByReference()->equals($bParameter->passedByReference())
				|| !$aParameter->getType()->equals($bParameter->getType())
			) {
				return false;
			}

			$aDefault = $aParameter->getDefaultValue();
			$bDefault = $bParameter->getDefaultValue();
			if ($aDefault === null || $bDefault === null) {
				if ($aDefault !== $bDefault) {
					return false;
				}
				continue;
			}
			if (!$aDefault->equals($bDefault)) {
				return false;
			}
		}

		return true;
	}

}
