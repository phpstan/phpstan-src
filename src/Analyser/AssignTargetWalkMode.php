<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

use PHPStan\Turbo\ShadowedByTurboExtension;

/**
 * How AssignHandler::prepareTarget() walks the assignment target.
 *
 * Besides whether target sub-expressions are walked inside
 * enterExpressionAssign() scopes, the mode says whether the walk also prices
 * the whole target as a read: `$lvalue OP= ...` reads the old value of
 * `$lvalue`, and `$lvalue ??= ...` reads it with isset() semantics (no
 * undefined-variable/uninitialized-property reports; the read carries the
 * isset descriptor). The read happens inside the one target walk instead of
 * callers re-processing the target with a noop callback.
 *
 * @internal
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/AssignTargetWalkMode.cpp')]
final class AssignTargetWalkMode
{

	private function __construct(
		private bool $enterExpressionAssign,
		private bool $producesTargetReadResult,
		private bool $issetSemanticsForRead,
		private bool $targetWalked,
	)
	{
	}

	public static function assign(): self
	{
		return new self(true, false, false, false);
	}

	public static function virtualAssign(): self
	{
		return new self(false, false, false, false);
	}

	/**
	 * A virtual assign whose caller walked the target just before, with no
	 * evaluation in between: the target's sub-expressions are read from their
	 * stored results, not walked again.
	 */
	public static function virtualAssignOfWalkedTarget(): self
	{
		return new self(false, false, false, true);
	}

	public static function readModifyWrite(): self
	{
		return new self(false, true, false, false);
	}

	public static function coalesceReadModifyWrite(): self
	{
		return new self(true, true, true, false);
	}

	public function enterExpressionAssign(): bool
	{
		return $this->enterExpressionAssign;
	}

	public function producesTargetReadResult(): bool
	{
		return $this->producesTargetReadResult;
	}

	public function issetSemanticsForRead(): bool
	{
		return $this->issetSemanticsForRead;
	}

	public function isTargetWalked(): bool
	{
		return $this->targetWalked;
	}

}
