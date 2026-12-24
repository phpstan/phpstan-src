<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryNonEmptyStringType;
use PHPStan\Type\Accessory\AccessoryNonFalsyStringType;
use PHPStan\Type\Accessory\AccessoryNumericStringType;
use PHPStan\Type\Accessory\AccessoryUppercaseStringType;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantFloatType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Generic\TemplateFloatRangeType;
use function array_map;
use function get_class;
use function is_finite;
use function is_float;
use function is_nan;
use function max;
use function min;
use function pack;
use function sprintf;
use function unpack;
use const INF;
use const NAN;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * The floats from $min to $max, both included, in PHP's comparison order.
 *
 * The non-NAN floats are a finite ordered set, so every open interval of them
 * is a closed one: $f > 1.5 keeps exactly float<1.5000000000000002, max>.
 * PHP compares -0.0 and 0.0 as equal, so they are one point of that order:
 * a range never holds one zero without the other, and its zero bound is
 * stored as 0.0. NAN is in no range, so float<min, max> is float without NAN.
 *
 * The bounds compare as the floats they are, and next() and previous() step
 * to the neighbouring float.
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/FloatRangeType.cpp')]
class FloatRangeType extends FloatType implements CompoundType
{

	protected function __construct(private float $min, private float $max)
	{
		parent::__construct();
	}

	public static function fromInterval(float $min, float $max): Type
	{
		if (is_nan($min) || is_nan($max)) {
			throw new ShouldNotHappenException();
		}

		if ($min > $max) {
			return new NeverType();
		}

		$min = self::normalizeZero($min);
		$max = self::normalizeZero($max);
		if ($min === $max) {
			return new ConstantFloatType($min);
		}

		return new self($min, $max);
	}

	private static function normalizeZero(float $value): float
	{
		return $value === 0.0 ? 0.0 : $value;
	}

	/** The smallest float bigger than $value, which is neither NAN nor INF. */
	public static function next(float $value): float
	{
		return $value < 0.0 ? -self::moveMagnitude(-$value, false) : self::moveMagnitude($value, true);
	}

	/** The biggest float smaller than $value, which is neither NAN nor -INF. */
	public static function previous(float $value): float
	{
		return -self::next(-$value);
	}

	/**
	 * The float next to a non-negative one, away from zero or towards it: a
	 * float's bits read as an integer grow with the float's magnitude, so that
	 * integer is moved by one. It does not fit into an int of a 32-bit PHP, so
	 * it is moved as four 16-bit digits, the least significant one first.
	 */
	private static function moveMagnitude(float $value, bool $away): float
	{
		$digits = unpack('v4', pack('e', self::normalizeZero($value)));
		if ($digits === false) {
			throw new ShouldNotHappenException();
		}

		[$wrapsAt, $wrapsTo, $step] = $away ? [0xFFFF, 0, 1] : [0, 0xFFFF, -1];
		foreach ($digits as $i => $digit) {
			if ($digit !== $wrapsAt) {
				$digits[$i] += $step;
				break;
			}
			$digits[$i] = $wrapsTo;
		}

		$unpacked = unpack('e', pack('v4', ...$digits));
		if ($unpacked === false || !is_float($unpacked[1])) {
			throw new ShouldNotHappenException();
		}

		return $unpacked[1];
	}

	/**
	 * The bounds of a range or of a non-NAN constant.
	 *
	 * @return array{float, float}|null
	 */
	private static function getBounds(Type $type): ?array
	{
		if ($type instanceof self) {
			return [$type->min, $type->max];
		}

		if ($type instanceof ConstantFloatType && !is_nan($type->getValue())) {
			return [$type->getValue(), $type->getValue()];
		}

		return null;
	}

	/** The floats smaller than $value, NAN excluded. */
	public static function createAllSmallerThan(float $value): Type
	{
		if (is_nan($value) || $value === -INF) {
			return new NeverType();
		}

		return self::fromInterval(-INF, self::previous($value));
	}

	public static function createAllSmallerThanOrEqualTo(float $value): Type
	{
		if (is_nan($value)) {
			return new NeverType();
		}

		return self::fromInterval(-INF, $value);
	}

	public static function createAllGreaterThan(float $value): Type
	{
		if (is_nan($value) || $value === INF) {
			return new NeverType();
		}

		return self::fromInterval(self::next($value), INF);
	}

	public static function createAllGreaterThanOrEqualTo(float $value): Type
	{
		if (is_nan($value)) {
			return new NeverType();
		}

		return self::fromInterval($value, INF);
	}

	public function getMin(): float
	{
		return $this->min;
	}

	public function getMax(): float
	{
		return $this->max;
	}

	public function describe(VerbosityLevel $level): string
	{
		return $level->handle(
			static fn (): string => 'float',
			fn (): string => sprintf(
				'float<%s, %s>',
				$this->min === -INF ? 'min' : (new ConstantFloatType($this->min))->describe(VerbosityLevel::precise()),
				$this->max === INF ? 'max' : (new ConstantFloatType($this->max))->describe(VerbosityLevel::precise()),
			),
		);
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		$result = $this->acceptsWithoutReasons($type, $strictTypes);
		if ($result->yes() || (new ConstantFloatType(NAN))->isSuperTypeOf($type)->no()) {
			return $result;
		}

		// tell why when NAN is all that is not accepted
		if (!$this->acceptsWithoutReasons(TypeCombinator::remove($type, new ConstantFloatType(NAN)), $strictTypes)->yes()) {
			return $result;
		}

		return new AcceptsResult($result->result, [
			sprintf('NAN is in no float range. Use %s|NAN to accept it.', $this->describe(VerbosityLevel::precise())),
		]);
	}

	private function acceptsWithoutReasons(Type $type, bool $strictTypes): AcceptsResult
	{
		// an integer is coerced to the float closest to it, which keeps the order of the integers
		if ($type instanceof ConstantIntegerType) {
			return $this->isSuperTypeOf(new ConstantFloatType((float) $type->getValue()))->toAcceptsResult();
		}
		if ($type instanceof IntegerRangeType || get_class($type) === IntegerType::class) {
			$min = $type instanceof IntegerRangeType ? $type->getMin() : null;
			$max = $type instanceof IntegerRangeType ? $type->getMax() : null;

			return $this->isSuperTypeOf(self::fromInterval((float) ($min ?? PHP_INT_MIN), (float) ($max ?? PHP_INT_MAX)))->toAcceptsResult();
		}

		if ($type instanceof parent) {
			return $this->isSuperTypeOf($type)->toAcceptsResult();
		}

		if ($type instanceof CompoundType) {
			return $type->isAcceptedBy($this, $strictTypes);
		}

		return AcceptsResult::createNo();
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		$bounds = self::getBounds($type);
		if ($bounds !== null) {
			[$typeMin, $typeMax] = $bounds;
			if ($typeMax < $this->min || $this->max < $typeMin) {
				return IsSuperTypeOfResult::createNo();
			}

			if ($this->min <= $typeMin && $typeMax <= $this->max) {
				return IsSuperTypeOfResult::createYes();
			}

			return IsSuperTypeOfResult::createMaybe();
		}

		// NAN
		if ($type instanceof ConstantFloatType) {
			return IsSuperTypeOfResult::createNo();
		}

		if ($type instanceof parent) {
			return IsSuperTypeOfResult::createMaybe();
		}

		if ($type instanceof CompoundType) {
			return $type->isSubTypeOf($this);
		}

		return IsSuperTypeOfResult::createNo();
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		if ($otherType instanceof parent || $otherType instanceof IntersectionType) {
			return $otherType->isSuperTypeOf($this);
		}

		if ($otherType instanceof UnionType) {
			return IsSuperTypeOfResult::createNo()->or(...array_map(fn (Type $innerType): IsSuperTypeOfResult => $innerType->isSuperTypeOf($this), $otherType->getTypes()));
		}

		// the other type cannot tell floats apart
		return $otherType->isSuperTypeOf(new FloatType());
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		if ($acceptingType instanceof parent || $acceptingType instanceof IntersectionType) {
			return $acceptingType->isSuperTypeOf($this)->toAcceptsResult();
		}

		if ($acceptingType instanceof UnionType) {
			// AcceptsResult::or() takes a single operand, unlike IsSuperTypeOfResult::or()
			$result = AcceptsResult::createNo();
			foreach ($acceptingType->getTypes() as $innerType) {
				$result = $result->or($innerType->accepts($this, $strictTypes));
			}

			return $result;
		}

		// the other type cannot tell floats apart
		return $acceptingType->accepts(new FloatType(), $strictTypes);
	}

	public function isSmallerThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->compareEachPoint($otherType, false, false, $phpVersion) ?? parent::isSmallerThan($otherType, $phpVersion);
	}

	public function isSmallerThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->compareEachPoint($otherType, false, true, $phpVersion) ?? parent::isSmallerThanOrEqual($otherType, $phpVersion);
	}

	public function isGreaterThan(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->compareEachPoint($otherType, true, false, $phpVersion) ?? $otherType->isSmallerThan(new FloatType(), $phpVersion);
	}

	public function isGreaterThanOrEqual(Type $otherType, PhpVersion $phpVersion): TrinaryLogic
	{
		return $this->compareEachPoint($otherType, true, true, $phpVersion) ?? $otherType->isSmallerThanOrEqual(new FloatType(), $phpVersion);
	}

	/**
	 * Compares $otherType with each float of the range, the other type on the
	 * left of `<` or `<=` when $otherOnLeft. Numbers, booleans and null compare
	 * with the floats in their order, so the comparison holds for the whole range
	 * when it holds for both bounds. A bool or null compares by truthiness, which
	 * changes only at zero. Null for other types, which can compare with floats
	 * in any order.
	 */
	private function compareEachPoint(Type $otherType, bool $otherOnLeft, bool $orEqual, PhpVersion $phpVersion): ?TrinaryLogic
	{
		$ordered = TypeCombinator::union(new IntegerType(), new FloatType(), new BooleanType(), new NullType());
		if (!$ordered->isSuperTypeOf($otherType)->yes()) {
			return null;
		}

		$points = [new ConstantFloatType($this->min), new ConstantFloatType($this->max)];
		if (!$this->excludesZero()) {
			$points[] = new ConstantFloatType(0.0);
		}

		$results = [];
		foreach ($points as $point) {
			[$left, $right] = $otherOnLeft ? [$otherType, $point] : [$point, $otherType];
			$results[] = $orEqual ? $left->isSmallerThanOrEqual($right, $phpVersion) : $left->isSmallerThan($right, $phpVersion);
		}

		return TrinaryLogic::extremeIdentity(...$results);
	}

	public function equals(Type $type): bool
	{
		return $type instanceof self && $this->min === $type->min && $this->max === $type->max;
	}

	public function generalize(GeneralizePrecision $precision): Type
	{
		return new FloatType();
	}

	public function getSmallerType(PhpVersion $phpVersion): Type
	{
		$subtractedTypes = [
			new ConstantBooleanType(true),
			new ConstantFloatType(NAN),
			IntegerRangeType::createAllGreaterThanOrEqualTo($this->max),
			self::createAllGreaterThanOrEqualTo($this->max),
		];

		return TypeCombinator::remove(new MixedType(), TypeCombinator::union(...$subtractedTypes));
	}

	public function getSmallerOrEqualType(PhpVersion $phpVersion): Type
	{
		$subtractedTypes = [
			new ConstantFloatType(NAN),
			IntegerRangeType::createAllGreaterThan($this->max),
			self::createAllGreaterThan($this->max),
		];

		return TypeCombinator::remove(new MixedType(), TypeCombinator::union(...$subtractedTypes));
	}

	public function getGreaterType(PhpVersion $phpVersion): Type
	{
		$subtractedTypes = [
			new NullType(),
			new ConstantBooleanType(false),
			new ConstantFloatType(NAN),
			IntegerRangeType::createAllSmallerThanOrEqualTo($this->min),
			self::createAllSmallerThanOrEqualTo($this->min),
		];

		if ($this->excludesZero()) {
			$subtractedTypes[] = new ConstantBooleanType(true);
		}

		return TypeCombinator::remove(new MixedType(), TypeCombinator::union(...$subtractedTypes));
	}

	public function getGreaterOrEqualType(PhpVersion $phpVersion): Type
	{
		$subtractedTypes = [
			new ConstantFloatType(NAN),
			IntegerRangeType::createAllSmallerThan($this->min),
			self::createAllSmallerThan($this->min),
		];

		if ($this->excludesZero()) {
			$subtractedTypes[] = new NullType();
			$subtractedTypes[] = new ConstantBooleanType(false);
		}

		return TypeCombinator::remove(new MixedType(), TypeCombinator::union(...$subtractedTypes));
	}

	private function excludesZero(): bool
	{
		return $this->min > 0.0 || $this->max < 0.0;
	}

	public function toBoolean(): BooleanType
	{
		if ($this->excludesZero()) {
			return new ConstantBooleanType(true);
		}

		return new BooleanType();
	}

	public function toNumberSet(): NumberSet
	{
		return new NumberSet([], [[$this->min, $this->max]], false);
	}

	public function toExactNumberSet(): ?NumberSet
	{
		return $this->toNumberSet();
	}

	public function toInteger(): Type
	{
		// casting a float outside of the int range is undefined
		if ($this->min >= (float) PHP_INT_MIN && $this->max < (float) PHP_INT_MAX) {
			return IntegerRangeType::fromInterval((int) $this->min, (int) $this->max);
		}

		return new IntegerType();
	}

	public function toString(): Type
	{
		$types = [new StringType(), new AccessoryUppercaseStringType()];

		// only INF and -INF stringify as non-numeric strings
		if (is_finite($this->min) && is_finite($this->max)) {
			$types[] = new AccessoryNumericStringType();
		} else {
			$types[] = new AccessoryNonEmptyStringType();
		}

		// only 0.0 stringifies as '0', -0.0 is '-0'
		if ($this->excludesZero()) {
			$types[] = new AccessoryNonFalsyStringType();
		}

		return TypeCombinator::intersect(...$types);
	}

	public function toAbsoluteNumber(): Type
	{
		if ($this->min >= 0.0) {
			return $this;
		}

		if ($this->max <= 0.0) {
			return self::fromInterval(-$this->max, -$this->min);
		}

		return self::fromInterval(0.0, max(-$this->min, $this->max));
	}

	/**
	 * Return the intersection with another type, but only if it can be expressed in a simpler way than using
	 * IntersectionType
	 */
	public function tryIntersect(Type $otherType): ?Type
	{
		// a template stands for an unknown part of its range, not for all of it
		if ($otherType instanceof TemplateFloatRangeType) {
			return null;
		}

		$bounds = self::getBounds($otherType);
		if ($bounds !== null) {
			[$otherMin, $otherMax] = $bounds;

			return self::fromInterval(max($this->min, $otherMin), min($this->max, $otherMax));
		}

		// NAN
		if ($otherType instanceof ConstantFloatType) {
			return new NeverType();
		}

		if (get_class($otherType) === parent::class) {
			return $this;
		}

		return null;
	}

	/**
	 * Return the different with another type, or null if it cannot be represented.
	 */
	public function tryRemove(Type $typeToRemove): ?Type
	{
		if (get_class($typeToRemove) === parent::class) {
			return new NeverType();
		}

		if ($typeToRemove instanceof TemplateFloatRangeType) {
			return null;
		}

		$bounds = self::getBounds($typeToRemove);
		if ($bounds === null) {
			// NAN is in no range
			return $typeToRemove instanceof ConstantFloatType ? $this : null;
		}

		[$removeMin, $removeMax] = $bounds;
		if ($removeMax < $this->min || $this->max < $removeMin) {
			return $this;
		}

		$parts = [];
		if ($this->min < $removeMin) {
			$parts[] = self::fromInterval($this->min, self::previous($removeMin));
		}
		if ($removeMax < $this->max) {
			$parts[] = self::fromInterval(self::next($removeMax), $this->max);
		}

		return TypeCombinator::union(...$parts);
	}

	public function toPhpDocNode(): TypeNode
	{
		return new GenericTypeNode(new IdentifierTypeNode('float'), [
			$this->min === -INF ? new IdentifierTypeNode('min') : (new ConstantFloatType($this->min))->toPhpDocNode(),
			$this->max === INF ? new IdentifierTypeNode('max') : (new ConstantFloatType($this->max))->toPhpDocNode(),
		]);
	}

}
