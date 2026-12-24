<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\Type;

/**
 * Types scopeDependent() by what the scope knows about another expression,
 * one that does not appear in the asked call.
 */
class ScopeDependentExpressionTypeResolverExtension implements ExpressionTypeResolverExtension
{

	public function getType(Expr $expr, Scope $scope): ?Type
	{
		if (
			!$expr instanceof Expr\FuncCall
			|| !$expr->name instanceof Name
			|| $expr->name->getLast() !== 'scopeDependent'
		) {
			return null;
		}

		$flag = new Expr\FuncCall(new Name\FullyQualified('scopeDependentFlag'));

		return $scope->hasExpressionType($flag)->yes() ? new ConstantStringType('flagged') : null;
	}

}
