<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use function count;
use function str_contains;
use function strtolower;
use function trim;

#[AutowiredService]
final class MbConvertEncodingFunctionReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return $functionReflection->getName() === 'mb_convert_encoding';
	}

	public function getTypeFromFunctionCall(
		FunctionReflection $functionReflection,
		FuncCall $functionCall,
		Scope $scope,
	): ?Type
	{
		$args = $functionCall->getArgs();
		if (!isset($args[0])) {
			return null;
		}

		$argType = $scope->getType($args[0]->value);

		$initialReturnType = ParametersAcceptorSelector::selectFromArgs(
			$scope,
			$args,
			$functionReflection->getVariants(),
		)->getReturnType();

		$result = TypeCombinator::intersect($initialReturnType, $this->generalizeStringType($argType));
		if ($result instanceof NeverType) {
			$result = $initialReturnType;
		}

		if ($scope->getPhpVersion()->throwsValueErrorForInternalFunctions()->yes()) {
			if (!isset($args[2])) {
				return TypeCombinator::remove($result, new ConstantBooleanType(false));
			}
			$fromEncodingArgType = $scope->getType($args[2]->value);

			$returnFalseIfCannotDetectEncoding = false;
			if (!$fromEncodingArgType->isArray()->no()) {
				$constantArrays = $fromEncodingArgType->getConstantArrays();
				if (count($constantArrays) > 0) {
					foreach ($constantArrays as $constantArray) {
						// Unsealed extras can add further encoding candidates
						// on top of the explicit ones, so the list may hold
						// 2+ entries (auto-detect → may return false) even when
						// only one explicit value is present.
						if (count($constantArray->getValueTypes()) > 1 || $constantArray->isUnsealed()->yes()) {
							$returnFalseIfCannotDetectEncoding = true;
							break;
						}
					}
				} else {
					$returnFalseIfCannotDetectEncoding = true;
				}
			}
			if (!$returnFalseIfCannotDetectEncoding && !$fromEncodingArgType->isString()->no()) {
				$constantStrings = $fromEncodingArgType->getConstantStrings();
				if (count($constantStrings) > 0) {
					foreach ($constantStrings as $constantString) {
						if (
							str_contains($constantString->getValue(), ',')
							|| trim(strtolower($constantString->getValue())) === 'auto'
						) {
							$returnFalseIfCannotDetectEncoding = true;
							break;
						}
					}
				} else {
					$returnFalseIfCannotDetectEncoding = true;
				}
			}

			if (!$returnFalseIfCannotDetectEncoding) {
				return TypeCombinator::remove($result, new ConstantBooleanType(false));
			}
		}

		return TypeCombinator::union($result, new ConstantBooleanType(false));
	}

	/**
	 * The type with every string in it generalized to string, the converted strings can be any.
	 * TypeTraverser walks a recursive type's body and keeps its references, its values would be the type again.
	 */
	public function generalizeStringType(Type $type): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type->isString()->yes()) {
				return new StringType();
			}

			return $traverse($type);
		});
	}

}
