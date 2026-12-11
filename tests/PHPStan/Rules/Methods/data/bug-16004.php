<?php declare(strict_types = 1);

namespace Bug16004;

abstract class IntValueEnum
{
	/** @return static */
	abstract public static function get(int $value): self;

	/** @return int[] */
	abstract public static function getAllowedValues(): array;
}

abstract class StringValueEnum
{
	/** @return static */
	abstract public static function get(string $value): self;

	/** @return string[] */
	abstract public static function getAllowedValues(): array;
}

/**
 * @template TClass of StringValueEnum|IntValueEnum
 */
final class EnumRegistry
{

	/** @var array<int|string, StringValueEnum|IntValueEnum> */
	public array $values = [];

	/**
	 * @param class-string<TClass> $className
	 */
	public function __construct(string $className)
	{
		if (is_subclass_of($className, StringValueEnum::class) || is_subclass_of($className, IntValueEnum::class)) {
			// each value comes from the same class it is passed back to
			foreach ($className::getAllowedValues() as $value) {
				$this->values[$value] = $className::get($value);
			}
		}
	}

}

// the same correlation on an object receiver
abstract class IntBox
{
	abstract public function first(): int;

	abstract public function take(int $value): void;
}

abstract class StringBox
{
	abstract public function first(): string;

	abstract public function take(string $value): void;
}

/** @param IntBox|StringBox $box */
function inline($box): void
{
	$box->take($box->first()); // accepted
}

/** @param IntBox|StringBox $box */
function viaVariable($box): void
{
	$value = $box->first();
	$box->take($value); // reported
}

