<?php declare(strict_types = 1);

namespace PHPStan\Type\Traits;

use PHPStan\Php\PhpVersion;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\BooleanType;
use PHPStan\Type\CompoundType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\ConstantScalarType;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\Type;
use PHPStan\Type\ValueSet;
use function is_bool;

trait ConstantScalarTypeTrait
{

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		if ($type instanceof self) {
			return AcceptsResult::createFromBoolean($this->equals($type));
		}

		if ($type instanceof CompoundType) {
			return $type->isAcceptedBy($this, $strictTypes);
		}

		return parent::accepts($type, $strictTypes)->and(AcceptsResult::createMaybe());
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($type instanceof self) {
			return IsSuperTypeOfResult::createFromBoolean($this->equals($type));
		}

		if ($type instanceof parent) {
			return IsSuperTypeOfResult::createMaybe();
		}

		if ($type instanceof CompoundType) {
			return $type->isSubTypeOf($this);
		}

		return IsSuperTypeOfResult::createNo();
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		if (!$this instanceof ConstantScalarType) {
			throw new ShouldNotHappenException();
		}

		if ($type instanceof ConstantScalarType) {
			return new ConstantBooleanType(ValueSet::compareScalarValues($this->getValue(), $type->getValue(), $phpVersion) === 0);
		}

		if ($type->isConstantArray()->yes() && $type->isIterableAtLeastOnce()->no()) {
			// @phpstan-ignore equal.notAllowed, equal.invalid, equal.alwaysFalse
			return new ConstantBooleanType($this->getValue() == []); // phpcs:ignore
		}

		if ($type instanceof CompoundType) {
			return $type->looseCompare($this, $phpVersion);
		}

		return parent::looseCompare($type, $phpVersion);
	}

	public function equals(Type $type): bool
	{
		return $type instanceof self && $this->value === $type->value;
	}

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		if ($otherType instanceof ConstantScalarType) {
			$comparison = ValueSet::compareScalarValues($this->value, $otherType->getValue(), $phpVersion);
			return TrinaryLogic::createFromBoolean($comparison !== null && $comparison < 0);
		}

		if ($otherType instanceof CompoundType) {
			return $otherType->isGreaterThan($this, $phpVersion);
		}

		if (is_bool($this->value) && $otherType->getEnumCaseObject() !== null) {
			return TrinaryLogic::createFromBoolean($phpVersion->getVersionId() >= 80500 && $this->value === false);
		}

		return TrinaryLogic::createMaybe();
	}

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		if ($otherType instanceof ConstantScalarType) {
			$comparison = ValueSet::compareScalarValues($this->value, $otherType->getValue(), $phpVersion);
			return TrinaryLogic::createFromBoolean($comparison !== null && $comparison <= 0);
		}

		if ($otherType instanceof CompoundType) {
			return $otherType->isGreaterThanOrEqual($this, $phpVersion);
		}

		if (is_bool($this->value) && $otherType->getEnumCaseObject() !== null) {
			return TrinaryLogic::createFromBoolean($phpVersion->getVersionId() >= 80500);
		}

		return TrinaryLogic::createMaybe();
	}

	public function isConstantValue(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function isConstantScalarValue(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function getConstantScalarTypes(): array
	{
		return [$this];
	}

	public function getConstantScalarValues(): array
	{
		return [$this->getValue()];
	}

	public function getFiniteTypes(): array
	{
		return [$this];
	}

}
