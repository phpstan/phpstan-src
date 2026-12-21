<?php declare(strict_types = 1);

namespace BooleanAndAssert;

class Foo
{

	/** @return true */
	public function alwaysTrue(): bool
	{
		return true;
	}

	public function doFoo(bool $flag, mixed $v, ?string $s): void
	{
		if ($flag && assert(is_int($v)) && $v > 1) {
		}

		if ($flag && assert(is_int($v))) {
		}

		assert($s !== null) && assert(strlen($s) > 1);

		if ($flag && $this->alwaysTrue()) {
		}
	}

}
