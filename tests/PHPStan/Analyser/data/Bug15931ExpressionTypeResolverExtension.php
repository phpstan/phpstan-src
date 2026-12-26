<?php

namespace ExpressionTypeResolverExtension;

use Bug15931\Order;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

class Bug15931ExpressionTypeResolverExtension implements ExpressionTypeResolverExtension
{

	public function getType(Expr $expr, Scope $scope): ?Type
	{
		if ($scope->hasExpressionType($expr)->yes()) {
			return null;
		}

		if ($expr instanceof Expr\ArrayDimFetch) {
			if ($expr->var instanceof Expr\Variable && $expr->dim !== null) {
				return $scope->getType($expr->var)->getOffsetValueType($scope->getType($expr->dim));
			}

			if (
				!$expr->var instanceof Expr\PropertyFetch
				|| !$expr->var->name instanceof Identifier
				|| $expr->var->name->name !== 'options'
			) {
				return null;
			}
		} elseif ($expr instanceof Expr\StaticPropertyFetch) {
			if (!$expr->class instanceof Name || $scope->resolveName($expr->class) !== Order::class) {
				return null;
			}
		} elseif ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\MethodCall) {
			if (
				!$expr->name instanceof Identifier
				|| !in_array($expr->name->name, ['file', 'unknown', 'parent', 'getFile'], true)
				|| !(new ObjectType(Order::class))->isSuperTypeOf($scope->getType($expr->var))->yes()
			) {
				return null;
			}

			if ($expr->name->name === 'parent') {
				return TypeCombinator::addNull(new ObjectType(Order::class));
			}
		} else {
			return null;
		}

		return TypeCombinator::union(new StringType(), new NullType());
	}

}
