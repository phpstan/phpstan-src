<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\SideEffects;
use PHPStan\Type\DynamicFunctionSideEffectsExtension;
use function count;

/**
 * pg_fetch_result() moves the row pointer of the result only when it is not
 * given a row: pg_fetch_result($result, 0, 'id') returns the same value on
 * every call, pg_fetch_result($result, 'id') and
 * pg_fetch_result($result, null, 'id') return that of the next row.
 */
#[AutowiredService]
final class PgFetchResultSideEffectsExtension implements DynamicFunctionSideEffectsExtension
{

	private const ARGS_COUNT_WITH_ROW = 3;

	private const ROW_PARAMETER_POSITION = 1;

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return $functionReflection->getName() === 'pg_fetch_result';
	}

	public function getSideEffectsFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?SideEffects
	{
		$args = $functionCall->getArgs();
		if (count($args) !== self::ARGS_COUNT_WITH_ROW) {
			return null;
		}

		$rowArg = ReturnArgumentSideEffectsExtension::findArg($args, 'row', self::ROW_PARAMETER_POSITION);
		if ($rowArg === null || !$scope->getType($rowArg->value)->isNull()->no()) {
			return null;
		}

		return SideEffects::none();
	}

}
