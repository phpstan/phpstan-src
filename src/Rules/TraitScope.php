<?php declare(strict_types = 1);

namespace PHPStan\Rules;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Type\NeverType;
use function array_filter;
use function array_values;

/**
 * PHPStan analyses a trait in each class that uses it. A branch can be
 * unreachable in one class and reachable in another.
 */
final class TraitScope
{

	public static function isUnreachable(Scope $scope): bool
	{
		return $scope->isInTrait()
			&& $scope->hasVariableType('this')->yes()
			&& $scope->getVariableType('this') instanceof NeverType;
	}

	/**
	 * @param list<IdentifierRuleError> $errors
	 * @return list<IdentifierRuleError>
	 */
	public static function filterParentCallErrors(Scope $scope, Name|Expr $class, array $errors): array
	{
		if ($errors === [] || !$class instanceof Name || $class->toLowerString() !== 'parent' || !self::isUnreachable($scope)) {
			return $errors;
		}

		// PHP checks argument syntax even in unreachable code.
		return array_values(array_filter(
			$errors,
			static fn (IdentifierRuleError $error): bool => $error instanceof NonIgnorableRuleError,
		));
	}

}
