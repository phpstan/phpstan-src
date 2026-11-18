<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Turbo\ShadowedByTurboExtension;
use function sprintf;

/** @api */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ErrorType.cpp')]
class ErrorType extends MixedType
{

	/**
	 * @api
	 * @param Type|null $witnessType What some path is known to produce, see MixedType::__construct().
	 */
	public function __construct(private ?string $reason = null, ?Type $witnessType = null)
	{
		parent::__construct(witnessType: $witnessType);
	}

	public function getReason(): ?string
	{
		return $this->reason;
	}

	public function describe(VerbosityLevel $level): string
	{
		return $level->handle(
			static fn (): string => parent::describe($level),
			static fn (): string => parent::describe($level),
			fn (): string => '*ERROR*' . $this->describeWitnessType($level),
		);
	}

	private function describeWitnessType(VerbosityLevel $level): string
	{
		$witnessType = $this->getWitnessType();
		if ($witnessType === null) {
			return '';
		}

		if ($witnessType instanceof UnionType) {
			return sprintf('+(%s)', $witnessType->describe($level));
		}

		return sprintf('+%s', $witnessType->describe($level));
	}

	public function getIterableKeyType(): Type
	{
		return new ErrorType();
	}

	public function getIterableValueType(): Type
	{
		return new ErrorType();
	}

	public function subtract(Type $type): Type
	{
		$witnessType = $this->getWitnessType();

		return $this->recreate(false, null, $witnessType !== null ? TypeCombinator::remove($witnessType, $type) : null);
	}

	public function equals(Type $type): bool
	{
		if (!$type instanceof self) {
			return false;
		}

		$witnessType = $this->getWitnessType();
		$otherWitnessType = $type->getWitnessType();
		if ($witnessType === null || $otherWitnessType === null) {
			return $witnessType === $otherWitnessType;
		}

		return $witnessType->equals($otherWitnessType);
	}

	/** An error has nothing subtracted and is not an explicit mixed. */
	protected function recreate(bool $isExplicitMixed, ?Type $subtractedType, ?Type $witnessType): MixedType
	{
		return new self($this->reason, $witnessType);
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		return null;
	}

}
