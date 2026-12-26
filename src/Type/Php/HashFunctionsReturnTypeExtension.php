<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\Accessory\AccessoryLowercaseStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicFunctionReturnTypeExtension;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\NeverType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_key_exists;
use function array_map;
use function count;
use function hash_algos;
use function in_array;
use function is_bool;
use function strtolower;

#[AutowiredService]
final class HashFunctionsReturnTypeExtension implements DynamicFunctionReturnTypeExtension
{

	private const SUPPORTED_FUNCTIONS = [
		'hash' => [
			'cryptographic' => false,
			'possiblyFalse' => false,
			'binary' => 2,
		],
		'hash_file' => [
			'cryptographic' => false,
			'possiblyFalse' => true,
			'binary' => 2,
		],
		'hash_hkdf' => [
			'cryptographic' => true,
			'possiblyFalse' => false,
			'binary' => true,
		],
		'hash_hmac' => [
			'cryptographic' => true,
			'possiblyFalse' => false,
			'binary' => 3,
		],
		'hash_hmac_file' => [
			'cryptographic' => true,
			'possiblyFalse' => true,
			'binary' => 3,
		],
		'hash_pbkdf2' => [
			'cryptographic' => true,
			'possiblyFalse' => false,
			'binary' => 5,
		],
	];

	/** functions that always use the same algorithm */
	private const FIXED_ALGORITHM_FUNCTIONS = [
		'md5' => ['possiblyFalse' => false],
		'md5_file' => ['possiblyFalse' => true],
		'sha1' => ['possiblyFalse' => false],
		'sha1_file' => ['possiblyFalse' => true],
	];

	private const NON_CRYPTOGRAPHIC_ALGORITHMS = [
		'adler32',
		'crc32',
		'crc32b',
		'crc32c',
		'fnv132',
		'fnv1a32',
		'fnv164',
		'fnv1a64',
		'joaat',
		'murmur3a',
		'murmur3c',
		'murmur3f',
		'xxh32',
		'xxh64',
		'xxh3',
		'xxh128',
	];

	/** @var array<int, non-empty-string>|null */
	private ?array $hashAlgorithms = null;

	public function isFunctionSupported(FunctionReflection $functionReflection): bool
	{
		$name = strtolower($functionReflection->getName());
		return isset(self::SUPPORTED_FUNCTIONS[$name]) || isset(self::FIXED_ALGORITHM_FUNCTIONS[$name]);
	}

	public function getTypeFromFunctionCall(FunctionReflection $functionReflection, FuncCall $functionCall, Scope $scope): ?Type
	{
		$args = $functionCall->getArgs();
		if (!isset($args[0])) {
			return null;
		}

		$lowerFunctionName = strtolower($functionReflection->getName());
		if (array_key_exists($lowerFunctionName, self::FIXED_ALGORITHM_FUNCTIONS)) {
			$stringReturnType = $this->getStringReturnType(isset($args[1]) ? $scope->getType($args[1]->value) : new ConstantBooleanType(false));

			return self::FIXED_ALGORITHM_FUNCTIONS[$lowerFunctionName]['possiblyFalse']
				? TypeCombinator::union($stringReturnType, new ConstantBooleanType(false))
				: $stringReturnType;
		}
		if (!array_key_exists($lowerFunctionName, self::SUPPORTED_FUNCTIONS)) {
			throw new ShouldNotHappenException();
		}
		$functionData = self::SUPPORTED_FUNCTIONS[$lowerFunctionName];
		if (is_bool($functionData['binary'])) {
			$binaryType = new ConstantBooleanType($functionData['binary']);
		} elseif (isset($args[$functionData['binary']])) {
			$binaryType = $scope->getType($args[$functionData['binary']]->value);
		} else {
			$binaryType = new ConstantBooleanType(false);
		}

		$stringReturnType = $this->getStringReturnType($binaryType);

		$throwsValueError = $scope->getPhpVersion()->throwsValueErrorForInternalFunctions();
		$algorithmType = $scope->getType($args[0]->value);
		$constantAlgorithmTypes = $algorithmType->getConstantStrings();
		if (count($constantAlgorithmTypes) === 0) {
			if ($functionData['possiblyFalse'] || !$throwsValueError->yes()) {
				return new BenevolentUnionType([$stringReturnType, new ConstantBooleanType(false)]);
			}

			return $stringReturnType;
		}

		$neverType = new NeverType();
		$falseType = new ConstantBooleanType(false);
		if ($throwsValueError->yes()) {
			$invalidAlgorithmType = $neverType;
		} else {
			$invalidAlgorithmType = $falseType;
		}

		$returnTypes = array_map(
			function (ConstantStringType $type) use ($functionData, $stringReturnType, $invalidAlgorithmType) {
				$algorithm = strtolower($type->getValue());
				$hashAlgorithms = $this->hashAlgorithms ??= hash_algos();
				if (!in_array($algorithm, $hashAlgorithms, true)) {
					return $invalidAlgorithmType;
				}
				if ($functionData['cryptographic'] && in_array($algorithm, self::NON_CRYPTOGRAPHIC_ALGORITHMS, true)) {
					return $invalidAlgorithmType;
				}
				return $stringReturnType;
			},
			$constantAlgorithmTypes,
		);

		$returnType = TypeCombinator::union(...$returnTypes);

		if ($functionData['possiblyFalse'] && !$neverType->isSuperTypeOf($returnType)->yes()) {
			$returnType = TypeCombinator::union($returnType, $falseType);
		}

		return $returnType;
	}

	private function getStringReturnType(Type $binaryType): Type
	{
		$stringTypes = [
			new StringType(),
			new AccessoryNonFalsyStringType(),
		];
		if ($binaryType->toBoolean()->isFalse()->yes()) {
			$stringTypes[] = new AccessoryLowercaseStringType();
		}

		return new IntersectionType($stringTypes);
	}

}
