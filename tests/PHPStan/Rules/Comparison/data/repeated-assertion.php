<?php

namespace RepeatedAssertion;

use PHPStan\Tests\AssertionClass;

class Foo
{

	/** @param mixed $value */
	public function sameQuestion(AssertionClass $assertion, $value): void
	{
		$assertion->assertArray($value);
		$assertion->assertArray($value);
	}

	public function globalState(\ImpossibleMethodCall\Foo $assertion, string $path): void
	{
		if ($assertion->isSame(is_file($path), true)) {
			if ($assertion->isSame(is_file($path), true)) {
				echo $path;
			}
		}
	}

}
