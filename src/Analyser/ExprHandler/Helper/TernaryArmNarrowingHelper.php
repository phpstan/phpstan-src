<?php declare(strict_types = 1);

namespace PHPStan\Analyser\ExprHandler\Helper;

use PHPStan\Analyser\MutatingScope;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\SpecifiedTypes;
use PHPStan\Turbo\ReferencedByTurboExtension;

#[ReferencedByTurboExtension(key: 'ternaryArmNarrowingHelper')]
final class TernaryArmNarrowingHelper
{

	/**
	 * A ternary arm runs after the condition and can write what the condition
	 * narrowed - `count($rows) > 0 ? array_shift($rows) : null` may leave $rows
	 * empty. Drops the narrowings of expressions the arm's end scope no longer
	 * tracks (they were invalidated) or tracks outside the type they had when
	 * the arm started (they were reassigned).
	 */
	public static function removeTypesInvalidatedByArm(
		NodeScopeResolver $nodeScopeResolver,
		SpecifiedTypes $specifiedTypes,
		MutatingScope $armStartScope,
		MutatingScope $armEndScope,
	): SpecifiedTypes
	{
		foreach ([$specifiedTypes->getSureTypes(), $specifiedTypes->getSureNotTypes()] as $types) {
			foreach ($types as $exprString => [$expr]) {
				$startType = $nodeScopeResolver->findScopeStateType($expr, $armStartScope);
				if ($startType === null) {
					continue;
				}
				$endType = $nodeScopeResolver->findScopeStateType($expr, $armEndScope);
				if ($endType !== null && $startType->isSuperTypeOf($endType)->yes()) {
					continue;
				}
				$specifiedTypes = $specifiedTypes->removeExpr((string) $exprString); // @phpstan-ignore cast.useless
			}
		}

		return $specifiedTypes;
	}

}
