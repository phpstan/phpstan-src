<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name\FullyQualified;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\TrinaryLogic;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\BitwiseFlagHelper;
use PHPStan\Type\BooleanType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ConstantTypeHelper;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\FloatType;
use PHPStan\Type\IntegerRangeType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\RecursiveType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use stdClass;
use function is_bool;
use function json_decode;

#[AutowiredService]
final class JsonThrowOnErrorDynamicReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	/** @var array<string, int> */
	private array $argumentPositions = [
		'json_encode' => 1,
		'json_decode' => 3,
	];

	public function __construct(
		private ReflectionProvider $reflectionProvider,
		private BitwiseFlagHelper $bitwiseFlagAnalyser,
		#[AutowiredParameter(ref: '%featureToggles.jsonDecodeRecursiveType%')]
		private bool $jsonDecodeRecursiveType,
	)
	{
	}

	public function isFunctionSupported(
		FunctionReflection $functionReflection,
	): bool
	{
		if ($functionReflection->getName() === 'json_decode') {
			return true;
		}

		return $functionReflection->getName() === 'json_encode' && $this->reflectionProvider->hasConstant(new FullyQualified('JSON_THROW_ON_ERROR'), null);
	}

	public function getTypeFromFunctionCall(
		FunctionReflection $functionReflection,
		FuncCall $functionCall,
		Scope $scope,
	): Type
	{
		$argumentPosition = $this->argumentPositions[$functionReflection->getName()];
		$args = $functionCall->getArgs();
		$defaultReturnType = ParametersAcceptorSelector::selectFromArgs(
			$scope,
			$args,
			$functionReflection->getVariants(),
		)->getReturnType();

		if ($functionReflection->getName() === 'json_decode') {
			$defaultReturnType = $this->narrowTypeForJsonDecode($args, $scope, $defaultReturnType);
		}

		if (!isset($args[$argumentPosition])) {
			return $defaultReturnType;
		}

		$optionsExpr = $args[$argumentPosition]->value;
		if ($functionReflection->getName() === 'json_encode' && $this->bitwiseFlagAnalyser->bitwiseOrContainsConstant($optionsExpr, $scope, 'JSON_THROW_ON_ERROR')->yes()) {
			return TypeCombinator::remove($defaultReturnType, new ConstantBooleanType(false));
		}

		return $defaultReturnType;
	}

	/** @param list<Arg> $args */
	private function narrowTypeForJsonDecode(array $args, Scope $scope, Type $fallbackType): Type
	{
		if (!isset($args[0])) {
			return $fallbackType;
		}

		if ($this->jsonDecodeRecursiveType) {
			foreach ($args as $arg) {
				// the arguments cannot be told apart by their position
				if ($arg->unpack) {
					return $fallbackType;
				}
			}
		}

		$isForceArray = $this->isForceArray($args, $scope);

		$firstValueType = $scope->getType($args[0]->value);
		if ($firstValueType->getConstantStrings() !== []) {
			$types = [];

			foreach ($firstValueType->getConstantStrings() as $constantString) {
				$types[] = $this->resolveConstantStringType($constantString, $isForceArray);
			}

			return TypeCombinator::union(...$types);
		}

		if ($this->jsonDecodeRecursiveType) {
			if ($isForceArray->yes()) {
				$decodedType = $this->createDecodedJsonType(true);
			} elseif ($isForceArray->no()) {
				$decodedType = $this->createDecodedJsonType(false);
			} else {
				$decodedType = TypeCombinator::union($this->createDecodedJsonType(true), $this->createDecodedJsonType(false));
			}

			// keep a narrower return type that a stub declares
			return TypeCombinator::intersect($fallbackType, $decodedType);
		}

		if ($isForceArray->yes()) {
			return TypeCombinator::remove($fallbackType, new ObjectWithoutClassType());
		}

		return $fallbackType;
	}

	/**
	 * The type of any value json_decode() returns: a scalar or null, or a JSON array or object
	 * holding such values in turn, decoded to a list and a stdClass, or both to arrays when
	 * $objectsAsArrays. A numeric key of a JSON object decodes to an int key of the array.
	 *
	 * The union is benevolent, as a mixed result was, so a value used as one of its members
	 * without being checked is not reported.
	 */
	private function createDecodedJsonType(bool $objectsAsArrays): Type
	{
		return RecursiveType::create(static function (Type $self) use ($objectsAsArrays): Type {
			$types = [
				new StringType(),
				new IntegerType(),
				new FloatType(),
				new BooleanType(),
				new NullType(),
			];

			if ($objectsAsArrays) {
				$types[] = new ArrayType(new BenevolentUnionType([new IntegerType(), new StringType()]), $self);
			} else {
				$types[] = TypeCombinator::intersect(
					new ArrayType(IntegerRangeType::fromInterval(0, null), $self),
					new AccessoryArrayListType(),
				);
				$types[] = new ObjectType(stdClass::class);
			}

			return new BenevolentUnionType($types);
		});
	}

	/**
	 * Is "json_decode(..., true)"?
	 *
	 * @param list<Arg> $args
	 */
	private function isForceArray(array $args, Scope $scope): TrinaryLogic
	{
		$flagValue = $this->getFlagValue($args, $scope);
		if (!isset($args[1])) {
			return TrinaryLogic::createNo();
		}

		$secondArgType = $scope->getType($args[1]->value);
		$secondArgValues = [];
		foreach ($secondArgType->getConstantScalarValues() as $value) {
			if ($value === null) {
				$secondArgValues[] = $flagValue;
				continue;
			}
			if (!is_bool($value)) {
				if (!$this->jsonDecodeRecursiveType) {
					return TrinaryLogic::createNo();
				}

				// without strict types, PHP casts a scalar argument to bool
				$value = (bool) $value;
			}
			$secondArgValues[] = TrinaryLogic::createFromBoolean($value);
		}

		if ($secondArgValues === []) {
			if (!$this->jsonDecodeRecursiveType) {
				return TrinaryLogic::createNo();
			}

			// an argument of an unknown value may decode objects as arrays or not
			return TrinaryLogic::createMaybe();
		}

		return TrinaryLogic::extremeIdentity(...$secondArgValues);
	}

	private function resolveConstantStringType(ConstantStringType $constantStringType, TrinaryLogic $isForceArray): Type
	{
		$types = [];
		/** @var bool $asArray */
		foreach ($isForceArray->toBooleanType()->getConstantScalarValues() as $asArray) {
			$decodedValue = json_decode($constantStringType->getValue(), $asArray);
			$types[] = ConstantTypeHelper::getTypeFromValue($decodedValue);
		}

		return TypeCombinator::union(...$types);
	}

	/** @param list<Arg> $args */
	private function getFlagValue(array $args, Scope $scope): TrinaryLogic
	{
		if (!isset($args[3])) {
			return TrinaryLogic::createNo();
		}

		// depends on used constants, @see https://www.php.net/manual/en/json.constants.php#constant.json-object-as-array
		return $this->bitwiseFlagAnalyser->bitwiseOrContainsConstant($args[3]->value, $scope, 'JSON_OBJECT_AS_ARRAY');
	}

}
