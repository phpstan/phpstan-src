<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PhpParser\Node\Identifier;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Traits\NonArrayTypeTrait;
use PHPStan\Type\Traits\NonCallableTypeTrait;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use PHPStan\Type\Traits\NonGenericTypeTrait;
use PHPStan\Type\Traits\NonIterableTypeTrait;
use PHPStan\Type\Traits\NonObjectTypeTrait;
use PHPStan\Type\Traits\NonOffsetAccessibleTypeTrait;
use PHPStan\Type\Traits\OperatorTypeTrait;
use PHPStan\Type\Traits\UndecidedBooleanTypeTrait;
use PHPStan\Type\Traits\UndecidedComparisonTypeTrait;

/** @api */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/BooleanType.cpp')]
#[InstanceofDeprecated(insteadUse: 'Type::isBoolean()')]
class BooleanType implements Type
{

	use JustNullableTypeTrait;
	use NonArrayTypeTrait;
	use NonCallableTypeTrait;
	use NonIterableTypeTrait;
	use NonObjectTypeTrait;
	use UndecidedBooleanTypeTrait;
	use UndecidedComparisonTypeTrait;
	use NonGenericTypeTrait;
	use NonOffsetAccessibleTypeTrait;
	use NonGeneralizableTypeTrait;
	use OperatorTypeTrait;

	/** @api */
	public function __construct()
	{
	}

	public function getConstantStrings(): array
	{
		return [];
	}

	public function getConstantScalarTypes(): array
	{
		return [new ConstantBooleanType(true), new ConstantBooleanType(false)];
	}

	public function getConstantScalarValues(): array
	{
		return [true, false];
	}

	public function describe(VerbosityLevel $level): string
	{
		return 'bool';
	}

	public function toNumber(): Type
	{
		return $this->toInteger();
	}

	public function toBitwiseNotType(): Type
	{
		return new ErrorType();
	}

	public function toAbsoluteNumber(): Type
	{
		return $this->toNumber()->toAbsoluteNumber();
	}

	public function toString(): Type
	{
		return new UnionType([
			new ConstantStringType(''),
			new ConstantStringType('1'),
		]);
	}

	public function toInteger(): Type
	{
		return new UnionType([
			new ConstantIntegerType(0),
			new ConstantIntegerType(1),
		]);
	}

	public function toFloat(): Type
	{
		return new UnionType([
			new ConstantFloatType(0.0),
			new ConstantFloatType(1.0),
		]);
	}

	public function toArray(): Type
	{
		return new ConstantArrayType(
			[new ConstantIntegerType(0)],
			[$this],
			[1],
			isList: TrinaryLogic::createYes(),
		);
	}

	public function toArrayKey(): Type
	{
		return new UnionType([new ConstantIntegerType(0), new ConstantIntegerType(1)]);
	}

	public function toCoercedArgumentType(bool $strictTypes): Type
	{
		if (!$strictTypes) {
			return TypeCombinator::union($this->toInteger(), $this->toFloat(), $this->toString(), $this);
		}

		return $this;
	}

	public function isOffsetAccessLegal(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function getKindMask(): int
	{
		return TypeKind::BOOL;
	}

	public function isNull(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isTrue(): TrinaryLogic
	{
		return TrinaryLogic::createMaybe();
	}

	public function isFalse(): TrinaryLogic
	{
		return TrinaryLogic::createMaybe();
	}

	public function isBoolean(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function isScalar(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return new BooleanType();
	}

	public function tryRemove(Type $typeToRemove): ?Type
	{
		if ($typeToRemove instanceof ConstantBooleanType) {
			return new ConstantBooleanType(!$typeToRemove->getValue());
		}

		return null;
	}

	public function getFiniteTypes(): array
	{
		return [
			new ConstantBooleanType(true),
			new ConstantBooleanType(false),
		];
	}

	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type
	{
		return $this->toValueSet()->arithmeticPower($exponent->toValueSet(), $phpVersion);
	}

	public function toPhpDocNode(): TypeNode
	{
		return new IdentifierTypeNode('bool');
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		return $position->isScalarAllowed() ? new Identifier('bool') : null;
	}

	public function toTrinaryLogic(): TrinaryLogic
	{
		if ($this->isTrue()->yes()) {
			return TrinaryLogic::createYes();
		}
		if ($this->isFalse()->yes()) {
			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::createMaybe();
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return false;
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return false;
	}

	public function toValueSet(): ValueSet
	{
		return ValueSet::createBooleans(true, true);
	}

	public function tryUnion(Type $otherType): ?Type
	{
		return null;
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		return null;
	}

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		if ($otherType->isNull()->yes() || ($phpVersion->getVersionId() < 80500 && $otherType->getEnumCaseObject() !== null)) {
			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::createMaybe();
	}

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		if ($otherType->getEnumCaseObject() !== null) {
			return TrinaryLogic::createFromBoolean($phpVersion->getVersionId() >= 80500);
		}

		return TrinaryLogic::createMaybe();
	}

}
