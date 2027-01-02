<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Foreach_;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function spl_object_id;

#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ExpressionTypeHolder.cpp')]
final class ExpressionTypeHolder
{

	private static int $lastValueId = 0;

	/**
	 * @param Type|null $narrowedFrom The type of the value the expression held before narrowing refined it into $type, null when $type is that value's own type.
	 * @param int|null $valueId Shared by the variables and properties of one scope that hold the same value, null when no other one is known to hold it. Only a certainly defined one has it. Never comparable between scopes, see MutatingScope::describeSharedValues(), except for the negative IDs of createForeachValueId().
	 */
	public function __construct(
		private readonly Expr $expr,
		private readonly Type $type,
		private readonly TrinaryLogic $certainty,
		private readonly ?Type $narrowedFrom = null,
		private readonly ?int $valueId = null,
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

	public static function createValueId(): int
	{
		return ++self::$lastValueId;
	}

	/**
	 * The ID of the value the current iteration of $foreach binds to its value
	 * variable, or to its key variable. It is the same in every walk of the loop,
	 * so a variable has it as long as it still holds what the foreach gave it.
	 */
	public static function createForeachValueId(Foreach_ $foreach, bool $isKey): int
	{
		return -2 * spl_object_id($foreach) - ($isKey ? 1 : 0);
	}

	public static function isForeachKeyValueId(?int $valueId): bool
	{
		return $valueId !== null && $valueId < 0 && $valueId % 2 !== 0;
	}

	/** Does not compare the value IDs, which only have a meaning together with the other holders of a scope. */
	public function equalTypes(self $other): bool
	{
		if ($this === $other) {
			return true;
		}

		return $this->type === $other->type || $this->type->equals($other->type);
	}

	/** Does not compare the value IDs, which only have a meaning together with the other holders of a scope. */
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

	/** The caller settles the value ID with joinValueId() when the holders have different ones. */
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

		$valueId = $this->valueId === $other->valueId ? $this->valueId : null;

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
					return new self($this->expr, $narrowedFrom, $this->certainty->and($other->certainty), null, $valueId);
				}

				$type = $widened;
			}

			return new self(
				$this->expr,
				$type,
				$this->certainty->and($other->certainty),
				$narrowedFrom,
				$valueId,
			);
		}

		return new self(
			$this->expr,
			TypeCombinator::widen(TypeCombinator::joinValues($this->type, $other->type)),
			$this->certainty->and($other->certainty),
			null,
			$valueId,
		);
	}

	/** A holder of $type for the values this holder and $other hold, still narrowed from the value both were narrowed from. */
	public function generalize(self $other, Type $type): self
	{
		$valueId = $this->valueId === $other->valueId ? $this->valueId : null;
		$narrowedFrom = $this->narrowedFrom ?? $this->type;
		$otherNarrowedFrom = $other->narrowedFrom ?? $other->type;
		if (
			($this->narrowedFrom !== null || $other->narrowedFrom !== null)
			&& ($narrowedFrom === $otherNarrowedFrom || $narrowedFrom->equals($otherNarrowedFrom))
		) {
			return new self($this->expr, $type, $this->certainty, $narrowedFrom, $valueId);
		}

		return new self($this->expr, $type, $this->certainty, null, $valueId);
	}

	/** A holder of the same value refined into $type. */
	public function narrow(Expr $expr, Type $type, TrinaryLogic $certainty): self
	{
		return new self($expr, $type, $certainty, $this->narrowedFrom ?? $this->type, $this->valueId);
	}

	public function withValueId(?int $valueId): self
	{
		if ($this->valueId === $valueId) {
			return $this;
		}

		return new self($this->expr, $this->type, $this->certainty, $this->narrowedFrom, $valueId);
	}

	/**
	 * This join of $ours and $theirs with the ID of the value it holds. Variables
	 * that shared one value on each side share one after the join too, also when
	 * the sides know it under different IDs.
	 *
	 * @param array<string, int> $joinedValueIds the IDs given by the other joins of the same two scopes
	 */
	public function joinValueId(self $ours, self $theirs, array &$joinedValueIds): self
	{
		if ($ours->valueId === $theirs->valueId) {
			return $this->withValueId($ours->valueId);
		}
		if ($ours->valueId === null || $theirs->valueId === null) {
			return $this->withValueId(null);
		}

		return $this->withValueId($joinedValueIds[$ours->valueId . '-' . $theirs->valueId] ??= self::createValueId());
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

	public function getValueId(): ?int
	{
		return $this->valueId;
	}

}
