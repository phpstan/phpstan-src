<?php declare(strict_types = 1);

namespace Bug16088Signature;

class Base
{

	const KEY = 'base';

	/**
	 * @param array{static::KEY: int} $a
	 * @return array{static::KEY: int}
	 */
	public function doFoo(array $a): array
	{
		return $a;
	}

}

class Correct extends Base
{

	const KEY = 'correct';

	/**
	 * @param array{correct: int} $a
	 * @return array{correct: int}
	 */
	public function doFoo(array $a): array
	{
		return $a;
	}

}

class Wrong extends Base
{

	const KEY = 'wrong';

	/**
	 * @param array{base: int} $a
	 * @return array{base: int}
	 */
	public function doFoo(array $a): array
	{
		return $a;
	}

}
