<?php declare(strict_types = 1);

namespace PHPStan\Analyser;

/**
 * A unified diff of one file that fixes an error, computed against the contents with $originalHash.
 */
final class FixedErrorDiff
{

	public function __construct(
		public readonly string $file,
		public readonly string $originalHash,
		public readonly string $diff,
	)
	{
	}

	/**
	 * A marker that the error has a fix in $file, but its diff was not built in this analysis.
	 * The diffs of rules on collected data are built only when a consumer asks for them.
	 */
	public static function notBuilt(string $file): self
	{
		return new self($file, '', '');
	}

	public function isBuilt(): bool
	{
		return $this->originalHash !== '';
	}

	/**
	 * @param mixed[] $properties
	 */
	public static function __set_state(array $properties): self
	{
		return new self($properties['file'], $properties['originalHash'], $properties['diff']);
	}

}
