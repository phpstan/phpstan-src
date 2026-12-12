<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use ValueError;
use function array_key_exists;
use function array_map;
use function array_unique;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function mb_chr;
use function mb_internal_encoding;
use function mb_ord;

#[AutowiredService]
final class MbFunctionsReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	use MbFunctionsReturnTypeExtensionTrait;

	/** @var int[]  */
	private array $encodingPositionMap = [
		'mb_http_output' => 1,
		'mb_regex_encoding' => 1,
		'mb_internal_encoding' => 1,
		'mb_encoding_aliases' => 1,
		'mb_chr' => 2,
		'mb_ord' => 2,
	];

	public function __construct(
		#[AutowiredParameter(ref: '%featureToggles.mbChrOrdKeepFalse%')]
		private bool $mbChrOrdKeepFalse,
	)
	{
	}

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		return array_key_exists($functionReflection->getName(), $this->encodingPositionMap);
	}

	public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): Type
	{
		$args = $functionCall->getArgs();
		$returnType = ParametersAcceptorSelector::selectFromArgs(
			$scope,
			$args,
			$functionReflection->getVariants(),
		)->getReturnType();
		$positionEncodingParam = $this->encodingPositionMap[$functionReflection->getName()];

		if (count($args) < $positionEncodingParam) {
			if ($this->mbChrOrdKeepFalse && in_array($functionReflection->getName(), ['mb_chr', 'mb_ord'], true)) {
				return $this->getCharacterType($functionReflection->getName(), $args, [mb_internal_encoding()], $returnType, $scope);
			}

			return TypeCombinator::remove($returnType, new BooleanType());
		}

		$strings = $scope->getType($args[$positionEncodingParam - 1]->value)->getConstantStrings();
		$results = array_unique(array_map(fn (ConstantStringType $encoding): bool => $this->isSupportedEncoding($encoding->getValue(), $scope->getPhpVersion()), $strings));

		if ($returnType->equals(new UnionType([new StringType(), new BooleanType()]))) {
			return count($results) === 1 ? new ConstantBooleanType($results[0]) : new BooleanType();
		}

		if (count($results) === 1) {
			$invalidEncodingReturn = new ConstantBooleanType(false);
			if ($scope->getPhpVersion()->throwsOnInvalidMbStringEncoding()->yes()) {
				$invalidEncodingReturn = new NeverType();
			}

			if (!$results[0]) {
				return $invalidEncodingReturn;
			}

			if ($this->mbChrOrdKeepFalse && in_array($functionReflection->getName(), ['mb_chr', 'mb_ord'], true)) {
				$encodings = array_map(static fn (ConstantStringType $encoding): string => $encoding->getValue(), $strings);

				return $this->getCharacterType($functionReflection->getName(), $args, $encodings, $returnType, $scope);
			}

			return TypeCombinator::remove($returnType, new ConstantBooleanType(false));
		}

		return $returnType;
	}

	/**
	 * Keeps false, which mb_chr() and mb_ord() also return for a value the encoding cannot represent, unless constant arguments give the result.
	 *
	 * @param Arg[] $args
	 * @param list<string> $encodings
	 */
	private function getCharacterType(string $functionName, array $args, array $encodings, Type $returnType, Scope $scope): Type
	{
		if (count($args) === 0) {
			return $returnType;
		}

		$values = $scope->getType($args[0]->value)->getConstantScalarValues();
		if (count($values) === 0) {
			return $returnType;
		}

		$types = [];
		foreach ($values as $value) {
			foreach ($encodings as $encoding) {
				try {
					if ($functionName === 'mb_chr' && is_int($value)) {
						$result = @mb_chr($value, $encoding);
					} elseif ($functionName === 'mb_ord' && is_string($value)) {
						$result = @mb_ord($value, $encoding);
					} else {
						return $returnType;
					}
				} catch (ValueError) {
					if (!$scope->getPhpVersion()->throwsOnInvalidMbStringEncoding()->yes()) {
						return $returnType;
					}

					continue;
				}

				$types[] = $scope->getTypeFromValue($result);
			}
		}

		return TypeCombinator::union(...$types);
	}

}
