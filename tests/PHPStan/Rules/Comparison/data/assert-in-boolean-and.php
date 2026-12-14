<?php declare(strict_types = 1);

namespace AssertInBooleanAnd;

interface Mapping
{

	public function isOwningSide(): bool;

}

class Foo
{

	/** @var array<string, Mapping> */
	public array $mappings = [];

	public function narrowInCondition(string $name, string $column): ?string
	{
		if (
			isset($this->mappings[$name])
			&& assert($this->mappings[$name]->isOwningSide())
			&& $column !== ''
		) {
			return $name;
		}

		return null;
	}

	public function narrowCallable(object $api, string $action, bool $known): void
	{
		$callback = [$api, $action];
		if ($known && assert(is_callable($callback))) {
			$callback();
		}
	}

	public function chainedAsserts(?string $string): void
	{
		assert($string !== null) && assert(strlen($string) > 1);
	}

}
