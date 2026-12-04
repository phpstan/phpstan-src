<?php declare(strict_types = 1);

namespace TemplateUnionBoundInUnionParamFactory;

interface Foo {}
interface Bar {}

/**
 * @template-covariant T of Foo|Bar
 */
final class Range
{

	/** @var T|null */
	public $min;

	/** @var T|null */
	public $max;

	/**
	 * @param T|null $min
	 * @param T|null $max
	 */
	public function __construct($min, $max)
	{
		$this->min = $min;
		$this->max = $max;
	}

	/**
	 * @template TValue of Foo|Bar
	 * @param iterable<TValue|null> $values
	 * @return self<TValue>
	 */
	public static function fromValues(iterable $values): self
	{
		$min = null;
		$max = null;
		foreach ($values as $value) {
			if ($value === null) {
				continue;
			}
			if ($min === null) {
				$min = $value;
			}
			$max = $value;
		}

		return new self($min, $max);
	}

	/**
	 * @template TValue of Foo|Bar
	 * @param TValue $value
	 * @return self<TValue>
	 */
	public static function of($value): self
	{
		return new self($value, $value);
	}

}
