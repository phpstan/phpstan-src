<?php declare(strict_types = 1);

namespace Bug12725b;

class HelloWorld
{
	public function sayHello(): void
	{
		$a = ['a' => 1, 'b' => 'foo'] === ['b' => 'foo', 'a' => 1];
	}

	/** @param array{b: string, a: int} $b */
	public function sayHello2(array $b): void
	{
		$a = ['a' => 1, 'b' => 'foo'] === $b;
	}

	public function sayHello3(): void
	{
		$this->sayHello2(['a' => 1, 'b' => 'foo']); // no error
	}
}
