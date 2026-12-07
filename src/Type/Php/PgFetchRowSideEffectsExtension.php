<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\SideEffects;
use PHPStan\TrinaryLogic;
use PHPStan\Type\DynamicFunctionSideEffectsExtension;
use function count;
use function in_array;

/**
 * pg_fetch_*() return the next row of the result only when they are not given
 * one: pg_fetch_assoc($result, 0) and pg_fetch_result($result, 0, 'id') return
 * the same value on every call. With a row, pg_fetch_result() leaves the row
 * pointer alone, while the others set it to that row, so they still write
 * $result.
 */
#[AutowiredService]
final class PgFetchRowSideEffectsExtension implements DynamicFunctionSideEffectsExtension
{

	private const MIN_ARGS_COUNT_WITH_ROW = 2;

	// with two arguments, the second one of pg_fetch_result() is the field
	private const MIN_RESULT_ARGS_COUNT_WITH_ROW = 3;

	private const ROW_PARAMETER_POSITION = 1;

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return in_array($functionReflection->getName(), ['pg_fetch_array', 'pg_fetch_assoc', 'pg_fetch_result', 'pg_fetch_row'], true);
	}

	public function getSideEffectsFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?SideEffects
	{
		$args = $functionCall->getArgs();
		$isFetchResult = $functionReflection->getName() === 'pg_fetch_result';
		if (count($args) < ($isFetchResult ? self::MIN_RESULT_ARGS_COUNT_WITH_ROW : self::MIN_ARGS_COUNT_WITH_ROW)) {
			return null;
		}

		// how many arguments an unpacked one brings is not known
		foreach ($args as $arg) {
			if ($arg->unpack) {
				return null;
			}
		}

		$rowArg = ReturnArgumentSideEffectsExtension::findArg($args, 'row', self::ROW_PARAMETER_POSITION);
		if ($rowArg === null || !$scope->getType($rowArg->value)->isNull()->no()) {
			return null;
		}

		if ($isFetchResult) {
			return SideEffects::none();
		}

		return SideEffects::create([SideEffects::WRITES_ARGS], TrinaryLogic::createNo(), [], ['result' => TrinaryLogic::createYes()]);
	}

}
