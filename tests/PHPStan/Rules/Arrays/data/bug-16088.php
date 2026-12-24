<?php declare(strict_types = 1);

namespace Bug16088Offset;

class Base
{
	const KEY = 'base';

	/** @return array{a: static::KEY} */
	public function constantInValue(): array
	{
		return ['a' => static::KEY];
	}

	/** @return array{static::KEY: int} */
	public function constantInKey(): array
	{
		return [static::KEY => 1];
	}
}

class Child extends Base
{
	const KEY = 'child';
}

function test(Child $child): void
{
	echo $child->constantInKey()['child'];
	echo $child->constantInKey()['base'];
}
