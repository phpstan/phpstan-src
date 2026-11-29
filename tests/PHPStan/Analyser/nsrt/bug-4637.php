<?php declare(strict_types = 1);

namespace Bug4637;

use function PHPStan\Testing\assertType;

/**
 * @phpstan-type Primitive int|float|bool|string|array<int|string, Primitive>
 */
class Serializer
{

	/**
	 * @param Primitive $value
	 */
	public function serialize($value): void
	{
		assertType('array<int|string, Primitive>|bool|float|int|string', $value);
		if (is_array($value)) {
			foreach ($value as $item) {
				assertType('array<int|string, Primitive>|bool|float|int|string', $item);
				$this->serialize($item);
			}
		}
		$this->serialize(['a' => [1, 2.0, true, ['b' => 'c']]]);
	}

}
