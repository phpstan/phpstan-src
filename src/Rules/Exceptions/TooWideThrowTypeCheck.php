<?php declare(strict_types = 1);

namespace PHPStan\Rules\Exceptions;

use PHPStan\Analyser\ThrowPoint;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use function array_map;
use function array_values;

#[AutowiredService]
final class TooWideThrowTypeCheck
{

	public function __construct(
		#[AutowiredParameter(ref: '%exceptions.implicitThrows%')]
		private bool $implicitThrows,
	)
	{
	}

	/**
	 * @param ThrowPoint[] $throwPoints
	 * @return string[]
	 */
	public function check(Type $throwType, array $throwPoints): array
	{
		if ($throwType->isVoid()->yes()) {
			return [];
		}

		$members = $this->getMembers($throwType);
		$usedMembers = $this->getUsedMembers($throwType, $throwPoints);

		$throwClasses = [];
		foreach ($members as $i => $type) {
			if (isset($usedMembers[$i])) {
				continue;
			}

			$throwClasses[] = $type->describe(VerbosityLevel::typeOnly());
		}

		return $throwClasses;
	}

	/**
	 * The thrown types of the @throws type, check() reports the ones that are not thrown.
	 *
	 * @return list<Type>
	 */
	public function getMembers(Type $throwType): array
	{
		return array_values(TypeUtils::flattenTypes($throwType));
	}

	/**
	 * The members of the @throws type, as getMembers() lists them, that are thrown.
	 *
	 * @param ThrowPoint[] $throwPoints
	 * @return array<int, true>
	 */
	public function getUsedMembers(Type $throwType, array $throwPoints): array
	{
		$throwPointType = TypeCombinator::union(...array_map(function (ThrowPoint $throwPoint): Type {
			if (!$this->implicitThrows && !$throwPoint->isExplicit()) {
				return new NeverType();
			}

			return $throwPoint->getType();
		}, $throwPoints));

		$usedMembers = [];
		if ($throwPointType instanceof NeverType) {
			return $usedMembers;
		}

		foreach ($this->getMembers($throwType) as $i => $type) {
			if ($type->isSuperTypeOf($throwPointType)->no()) {
				continue;
			}

			$usedMembers[$i] = true;
		}

		return $usedMembers;
	}

}
