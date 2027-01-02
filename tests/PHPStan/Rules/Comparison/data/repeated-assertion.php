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

	/** @param array<int> $phpDoc */
	public function answeredByArgument(AssertionClass $assertion, array $native, $phpDoc): void
	{
		$assertion->assertArray($native);
		$assertion->assertArray($phpDoc);
	}

	public function unknownEffects(\ImpossibleMethodCall\Foo $assertion, string $path): void
	{
		if ($assertion->isSame(unknownEffects($path), true)) {
			if ($assertion->isSame(unknownEffects($path), true)) {
				echo $path;
			}
		}
	}

	public function notOnlyCondition(\ImpossibleMethodCall\Foo $assertion, string $path): void
	{
		if (intOrBool($path)) {
			if ($assertion->isSame(intOrBool($path), 'x')) {
				echo $path;
			}
		}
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

function unknownEffects(string $path): bool
{
	return $path === file_get_contents($path);
}

/**
 * @return int|bool
 * @phpstan-pure
 */
function intOrBool(string $path)
{
	return $path === 'a' ? strlen($path) : $path === 'b';
}
