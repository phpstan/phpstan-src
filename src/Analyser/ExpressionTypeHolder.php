<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ExpressionTypeHolder.cpp')]
final class ExpressionTypeHolder
{

	/**
	 * @param Type|null $narrowedFrom The type of the value the expression held before narrowing refined it into $type, null when $type is that value's own type.
	 */
	public function __construct(
		private readonly Expr $expr,
		private readonly Type $type,
		private readonly TrinaryLogic $certainty,
		private readonly ?Type $narrowedFrom = null,
	)
	{
	}

	public static function createYes(Expr $expr, Type $type): self
	{
		return new self($expr, $type, TrinaryLogic::createYes());
	}

	public static function createMaybe(Expr $expr, Type $type): self
	{
		return new self($expr, $type, TrinaryLogic::createMaybe());
	}

	public function equalTypes(self $other): bool
	{
		if ($this === $other) {
			return true;
		}

		return $this->type === $other->type || $this->type->equals($other->type);
	}

	public function equals(self $other): bool
	{
		if ($this === $other) {
			return true;
		}

		if (!$this->certainty->equals($other->certainty)) {
			return false;
		}

		return $this->type === $other->type || $this->type->equals($other->type);
	}

	public function and(self $other): self
	{
		if ($this->type === $other->type || $this->type->equals($other->type)) {
			if ($this->certainty->and($other->certainty)->yes()) {
				return $this;
			}

			if ($this->certainty->maybe()) {
				return $this;
			}

			return $other;
		}

		// paths that only narrowed the same value bring no new value to keep as a witness
		$narrowedFrom = $this->narrowedFrom ?? $this->type;
		$otherNarrowedFrom = $other->narrowedFrom ?? $other->type;
		if (
			($this->narrowedFrom !== null || $other->narrowedFrom !== null)
			&& ($narrowedFrom === $otherNarrowedFrom || $narrowedFrom->equals($otherNarrowedFrom))
		) {
			$type = TypeCombinator::union($this->type, $other->type);
			if ($type instanceof MixedType && $narrowedFrom instanceof MixedType && $narrowedFrom->getWitnessType() !== null) {
				// narrowing drops the witness, but the value still is what some path assigned it
				$type = $type->changeWitnessType(TypeCombinator::intersect($narrowedFrom->getWitnessType(), $type));
			}

			// the narrowings join back into a part of the value the scope already
			// held, but each condition splits every part again, so past the
			// widening limit the value they were narrowed from stands for them,
			// which unlike widening keeps that value as it was
			$widened = TypeCombinator::widen($type);
			if ($widened !== $type) {
				if ($narrowedFrom->isSuperTypeOf($type)->yes()) {
					return new self($this->expr, $narrowedFrom, $this->certainty->and($other->certainty));
				}

				$type = $widened;
			}

			return new self(
				$this->expr,
				$type,
				$this->certainty->and($other->certainty),
				$narrowedFrom,
			);
		}

		return new self(
			$this->expr,
			TypeCombinator::widen(TypeCombinator::joinValues($this->type, $other->type)),
			$this->certainty->and($other->certainty),
		);
	}

	/** A holder of $type for the values this holder and $other hold, still narrowed from the value both were narrowed from. */
	public function generalize(self $other, Type $type): self
	{
		$narrowedFrom = $this->narrowedFrom ?? $this->type;
		$otherNarrowedFrom = $other->narrowedFrom ?? $other->type;
		if (
			($this->narrowedFrom !== null || $other->narrowedFrom !== null)
			&& ($narrowedFrom === $otherNarrowedFrom || $narrowedFrom->equals($otherNarrowedFrom))
		) {
			return new self($this->expr, $type, $this->certainty, $narrowedFrom);
		}

		return new self($this->expr, $type, $this->certainty);
	}

	/** A holder of the same value refined into $type. */
	public function narrow(Expr $expr, Type $type, TrinaryLogic $certainty): self
	{
		return new self($expr, $type, $certainty, $this->narrowedFrom ?? $this->type);
	}

	public function getExpr(): Expr
	{
		return $this->expr;
	}

	public function getType(): Type
	{
		return $this->type;
	}

	public function getCertainty(): TrinaryLogic
	{
		return $this->certainty;
	}

	public function getNarrowedFrom(): ?Type
	{
		return $this->narrowedFrom;
	}

}
