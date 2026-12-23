<?php declare(strict_types = 1);

namespace PHPStan\Reflection\BetterReflection\SourceLocator;

use PhpParser\Node;
use PHPStan\Reflection\ConstantNameHelper;
use PHPStan\ShouldNotHappenException;

final class ConstantNodePosition
{

	/**
	 * The position of the constant in a `const` statement that declares more than one.
	 * Null for a define() call, which declares one constant.
	 */
	public static function find(Node\Stmt\Const_|Node\Expr\FuncCall $constantNode, string $normalizedConstantName): ?int
	{
		if ($constantNode instanceof Node\Expr\FuncCall) {
			return null;
		}

		/** @var int $position */
		foreach ($constantNode->consts as $position => $const) {
			if ($const->namespacedName === null) {
				throw new ShouldNotHappenException();
			}

			if (ConstantNameHelper::normalize($const->namespacedName->toString()) === $normalizedConstantName) {
				return $position;
			}
		}

		throw new ShouldNotHappenException();
	}

}
