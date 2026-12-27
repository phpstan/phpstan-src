<?php declare(strict_types = 1);

namespace PHPStan\Type\Traits;

use PHPStan\Php\PhpVersion;
use PHPStan\Reflection\MissingStaticAccessorInstanceException;
use PHPStan\TrinaryLogic;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;

trait UndecidedComparisonTypeTrait
{

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		try {
			if ($otherType->getEnumCaseObject() !== null) {
				return TrinaryLogic::createNo();
			}
		} catch (MissingStaticAccessorInstanceException) {
			// Standalone type-family smoke has no reflection provider.
		}

		if ($otherType->isNull()->yes()) {
			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::createMaybe();
	}

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		if ($otherType->isNull()->yes() && $this->isObject()->yes()) {
			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::createMaybe();
	}

	public function getSmallerType(PhpVersion $phpVersion): Type
	{
		return new MixedType();
	}

	public function getSmallerOrEqualType(PhpVersion $phpVersion): Type
	{
		return new MixedType();
	}

	public function getGreaterType(PhpVersion $phpVersion): Type
	{
		return new MixedType(subtractedType: new NullType());
	}

	public function getGreaterOrEqualType(PhpVersion $phpVersion): Type
	{
		if ($this->isObject()->yes()) {
			return new MixedType(subtractedType: new NullType());
		}

		return new MixedType();
	}

}
